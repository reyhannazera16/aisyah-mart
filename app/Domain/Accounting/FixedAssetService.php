<?php

namespace App\Domain\Accounting;

use App\Domain\Audit\AuditLogger;
use App\Domain\Finance\CashLedger;
use App\Domain\Inventory\InventoryException;
use App\Domain\Settings\NumberSequence;
use App\Domain\Support\Dec;
use App\Domain\Support\TxDate;
use App\Models\FixedAsset;
use App\Models\FixedAssetDepreciation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Aset tetap: pencatatan perolehan, penyusutan garis lurus bulanan, dan pelepasan (jual/hapus).
 *
 * Penyusutan per bulan = (harga perolehan − nilai sisa) ÷ umur (bulan); berhenti saat nilai buku = nilai sisa.
 */
class FixedAssetService
{
    public function __construct(private JournalService $journal, private CashLedger $cash) {}

    public function create(array $data): FixedAsset
    {
        return DB::transaction(function () use ($data) {
            $cost = Dec::round($data['cost'], 2);
            $residual = Dec::round($data['residual_value'] ?? 0, 2);
            $accum = Dec::round($data['accumulated_depreciation'] ?? 0, 2);
            if (! Dec::isPositive($cost) || Dec::cmp($residual, $cost) >= 0 || Dec::cmp(Dec::add($accum, $residual, 2), $cost) > 0) {
                throw new InventoryException('Harga perolehan harus lebih besar dari nilai sisa + akumulasi penyusutan.');
            }
            $acq = $data['acquisition'];
            if ($acq === 'cash' && empty($data['cash_account_id'])) {
                throw new InventoryException('Pilih akun kas/bank pembayaran.');
            }
            $date = Carbon::parse($data['acquisition_date']);
            $asset = FixedAsset::create([
                'code' => NumberSequence::next('fixed_asset', periodic: false), 'name' => $data['name'], 'category' => $data['category'] ?? null,
                'location' => $data['location'] ?? null, 'acquisition_date' => $date->toDateString(), 'cost' => $cost, 'residual_value' => $residual,
                'useful_life_months' => (int) $data['useful_life_months'], 'accumulated_depreciation' => $in = in_array($acq, ['opening', 'existing'], true) ? $accum : '0',
                'depreciation_start' => ($data['depreciation_start'] ?? null) ?: $date->copy()->startOfMonth()->toDateString(),
                'acquisition' => $acq, 'cash_account_id' => $acq === 'cash' ? $data['cash_account_id'] : null, 'notes' => $data['notes'] ?? null, 'status' => 'active',
            ]);
            $poster = app(AccountingPoster::class);
            $lines = match ($acq) {
                'cash' => [['fixed_asset', $cost, 0], [$poster->cashGl($asset->cash_account_id), 0, $cost]],
                'payable' => [['fixed_asset', $cost, 0], ['other_payable', 0, $cost]],
                'opening' => [['fixed_asset', $cost, 0], ['accum_depreciation', 0, $in], ['opening_equity', 0, Dec::sub($cost, $in, 2)]],
                // nilai buku sudah ada di akun Aset Tetap (saldo awal impor): pecah jadi harga perolehan & akumulasi
                'existing' => Dec::isPositive($in) ? [['fixed_asset', $in, 0], ['accum_depreciation', 0, $in]] : [],
            };
            if ($acq === 'cash') {
                $this->cash->record($asset->cash_account_id, 'out', 'asset_purchase', $cost, $asset, $asset->code, "Pembelian aset {$asset->name}", TxDate::parse($date->toDateString()));
            }
            if ($lines !== []) {
                $this->journal->post($date->toDateString(), "Perolehan aset {$asset->code} {$asset->name}", 'manual', $lines, $asset, $asset->code);
            }
            AuditLogger::log('created', $asset, "Aset {$asset->code} {$asset->name} dicatat (Rp".number_format((float) $cost, 0, ',', '.').')');

            return $asset;
        });
    }

    /**
     * Hitung & bukukan penyusutan sampai akhir bulan $period (YYYY-MM) untuk semua aset aktif. Idempoten per bulan.
     *
     * @return array{assets: int, amount: string, months: int}
     */
    public function depreciate(string $period): array
    {
        return DB::transaction(function () use ($period) {
            $end = Carbon::createFromFormat('Y-m', $period)->endOfMonth()->startOfDay();
            $rows = [];
            $total = '0';
            foreach (FixedAsset::where('status', 'active')->where('depreciation_start', '<=', $end)->lockForUpdate()->get() as $a) {
                $last = FixedAssetDepreciation::where('fixed_asset_id', $a->id)->max('period');
                $month = $last ? Carbon::createFromFormat('Y-m', $last)->addMonthNoOverflow()->startOfMonth() : Carbon::parse($a->depreciation_start)->startOfMonth();
                $accum = $a->accumulated_depreciation;
                $limit = Dec::sub($a->cost, $a->residual_value, 2);
                while ($month->lte($end) && Dec::cmp($accum, $limit) < 0) {
                    $amount = Dec::min($a->monthly(), Dec::sub($limit, $accum, 2));
                    $rows[] = ['fixed_asset_id' => $a->id, 'period' => $month->format('Y-m'), 'amount' => $amount];
                    $accum = Dec::add($accum, $amount, 2);
                    $total = Dec::add($total, $amount, 2);
                    $month->addMonthNoOverflow();
                }
                $a->forceFill(['accumulated_depreciation' => $accum])->saveQuietly();
            }
            if ($rows === []) {
                return ['assets' => 0, 'amount' => '0', 'months' => 0];
            }
            $entry = $this->journal->post($end->toDateString(), "Penyusutan aset tetap s/d {$period}", 'manual',
                [['exp_depreciation', $total, 0], ['accum_depreciation', 0, $total]], null, "SUSUT-{$period}");
            foreach ($rows as $r) {
                FixedAssetDepreciation::create($r + ['journal_entry_id' => $entry?->id]);
            }
            AuditLogger::log('posted', null, "Penyusutan aset s/d {$period}: Rp".number_format((float) $total, 0, ',', '.'));

            return ['assets' => count(array_unique(array_column($rows, 'fixed_asset_id'))), 'amount' => $total, 'months' => count($rows)];
        });
    }

    /** Jual / hapus aset: laba/rugi = hasil penjualan − nilai buku. */
    public function dispose(FixedAsset $a, array $data): FixedAsset
    {
        return DB::transaction(function () use ($a, $data) {
            $a = FixedAsset::whereKey($a->id)->lockForUpdate()->firstOrFail();
            if ($a->status !== 'active') {
                throw new InventoryException('Aset ini sudah dilepas.');
            }
            $date = Carbon::parse($data['date']);
            $proceeds = Dec::round($data['proceeds'] ?? 0, 2);
            $book = $a->bookValue();
            $diff = Dec::sub($proceeds, $book, 2);
            $poster = app(AccountingPoster::class);
            $lines = [['accum_depreciation', $a->accumulated_depreciation, 0], ['fixed_asset', 0, $a->cost]];
            if (Dec::isPositive($proceeds)) {
                if (empty($data['cash_account_id'])) {
                    throw new InventoryException('Pilih akun kas/bank penerima hasil penjualan.');
                }
                $lines[] = [$poster->cashGl((int) $data['cash_account_id']), $proceeds, 0];
                $this->cash->record((int) $data['cash_account_id'], 'in', 'asset_sale', $proceeds, $a, $a->code, "Penjualan aset {$a->name}", TxDate::parse($date->toDateString()));
            }
            if (Dec::isPositive($diff)) {
                $lines[] = ['asset_gain', 0, $diff];
            } elseif (Dec::isNegative($diff)) {
                $lines[] = ['asset_loss', Dec::neg($diff, 2), 0];
            }
            $this->journal->post($date->toDateString(), "Pelepasan aset {$a->code} {$a->name}", 'manual', $lines, $a, $a->code);
            $a->forceFill(['status' => 'disposed', 'disposed_at' => $date->toDateString(), 'disposal_proceeds' => $proceeds, 'disposal_note' => $data['note'] ?? null])->saveQuietly();
            AuditLogger::log('updated', $a, "Aset {$a->code} dilepas; ".(Dec::isNegative($diff) ? 'rugi' : 'laba').' Rp'.number_format(abs((float) $diff), 0, ',', '.'));

            return $a;
        });
    }
}
