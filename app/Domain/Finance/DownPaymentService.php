<?php

namespace App\Domain\Finance;

use App\Domain\Accounting\AccountingPoster;
use App\Domain\Accounting\JournalService;
use App\Domain\Audit\AuditLogger;
use App\Domain\Inventory\InventoryException;
use App\Domain\Settings\NumberSequence;
use App\Domain\Support\Dec;
use App\Domain\Support\TxDate;
use App\Models\DownPayment;
use App\Models\DownPaymentApplication;
use App\Models\PurchaseInvoice;
use App\Models\Sale;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Uang muka.
 * Pelanggan: kas bertambah, dicatat sebagai kewajiban "Uang Muka Pelanggan" sampai dipakai melunasi faktur penjualan.
 * Supplier: kas berkurang, dicatat sebagai aset "Uang Muka Pembelian" sampai dipakai melunasi faktur pembelian.
 * Uang muka bukan pendapatan/biaya — laba baru diakui saat faktur dibuat.
 */
class DownPaymentService
{
    public function __construct(private CashLedger $cash, private JournalService $journal) {}

    public function create(array $data): DownPayment
    {
        return DB::transaction(function () use ($data) {
            $customer = $data['party_type'] === 'customer';
            $dp = DownPayment::create([
                'number' => NumberSequence::next($customer ? 'down_payment_customer' : 'down_payment_supplier'),
                'party_type' => $data['party_type'],
                'customer_id' => $customer ? $data['customer_id'] : null,
                'supplier_id' => $customer ? null : $data['supplier_id'],
                'date' => $data['date'], 'amount' => Dec::round($data['amount'], 2), 'cash_account_id' => $data['cash_account_id'],
                'reference' => $data['reference'] ?? null, 'notes' => $data['notes'] ?? null, 'status' => 'open',
            ]);
            $date = TxDate::parse($data['date']);
            $party = $dp->partyName();
            $this->cash->record($dp->cash_account_id, $customer ? 'in' : 'out', 'down_payment', $dp->amount, $dp, $dp->number, ($customer ? 'Uang muka dari ' : 'Uang muka ke ').$party, $date);
            $gl = app(AccountingPoster::class)->cashGl($dp->cash_account_id);
            $lines = $customer ? [[$gl, $dp->amount, 0], ['customer_deposit', 0, $dp->amount]] : [['supplier_advance', $dp->amount, 0], [$gl, 0, $dp->amount]];
            $this->journal->post($date->toDateString(), ($customer ? 'Uang muka pelanggan ' : 'Uang muka supplier ')."{$dp->number} — {$party}", 'voucher', $lines, $dp, $dp->number);
            AuditLogger::log('posted', $dp, "Uang muka {$dp->number} Rp".number_format((float) $dp->amount, 0, ',', '.')." ({$party})");

            return $dp;
        });
    }

    /** Pakai uang muka untuk mengurangi sisa tagihan faktur penjualan (pelanggan) atau faktur pembelian (supplier). */
    public function apply(DownPayment $dp, Model $target, string $amount, ?string $date = null): DownPaymentApplication
    {
        return DB::transaction(function () use ($dp, $target, $amount, $date) {
            $dp = DownPayment::whereKey($dp->id)->lockForUpdate()->firstOrFail();
            $target = $target::whereKey($target->getKey())->lockForUpdate()->firstOrFail();
            $customer = $dp->party_type === 'customer';
            if ($dp->status !== 'open') {
                throw new InventoryException('Uang muka ini sudah habis dipakai atau dibatalkan.');
            }
            if ($customer && (! $target instanceof Sale || $target->customer_id !== $dp->customer_id)) {
                throw new InventoryException('Uang muka pelanggan hanya bisa dipakai untuk faktur pelanggan yang sama.');
            }
            if (! $customer && (! $target instanceof PurchaseInvoice || $target->supplier_id !== $dp->supplier_id)) {
                throw new InventoryException('Uang muka supplier hanya bisa dipakai untuk faktur supplier yang sama.');
            }
            if ($target->status !== 'posted') {
                throw new InventoryException('Faktur ini sudah dibatalkan.');
            }
            $amount = Dec::round($amount, 2);
            if (! Dec::isPositive($amount) || Dec::cmp($amount, $dp->remaining()) > 0 || Dec::cmp($amount, $target->balance_due) > 0) {
                throw new InventoryException('Jumlah melebihi sisa uang muka (Rp'.number_format((float) $dp->remaining(), 0, ',', '.').') atau sisa tagihan (Rp'.number_format((float) $target->balance_due, 0, ',', '.').').');
            }
            $date = TxDate::parse($date ?? now()->toDateString());
            $balance = Dec::sub($target->balance_due, $amount, 2);
            $target->forceFill(['paid_amount' => Dec::add($target->paid_amount, $amount, 2), 'balance_due' => $balance,
                'payment_status' => Dec::isZero($balance) ? 'paid' : 'partial'])->saveQuietly();
            $applied = Dec::add($dp->applied_amount, $amount, 2);
            $dp->forceFill(['applied_amount' => $applied, 'status' => Dec::cmp($applied, $dp->amount) >= 0 ? 'used' : 'open'])->saveQuietly();
            $app = DownPaymentApplication::create(['down_payment_id' => $dp->id, 'applicable_type' => $target->getMorphClass(), 'applicable_id' => $target->getKey(),
                'amount' => $amount, 'date' => $date->toDateString(), 'created_by' => Auth::id()]);
            $lines = $customer ? [['customer_deposit', $amount, 0], ['receivable', 0, $amount]] : [['payable', $amount, 0], ['supplier_advance', 0, $amount]];
            $this->journal->post($date->toDateString(), "Pakai uang muka {$dp->number} untuk {$target->number}", 'voucher', $lines, $app, $dp->number);
            AuditLogger::log('payment', $target, "Uang muka {$dp->number} dipakai Rp".number_format((float) $amount, 0, ',', '.')." untuk {$target->number}");

            return $app;
        });
    }

    public function void(DownPayment $dp, string $reason): DownPayment
    {
        return DB::transaction(function () use ($dp, $reason) {
            $dp = DownPayment::whereKey($dp->id)->lockForUpdate()->firstOrFail();
            if ($dp->status === 'void') {
                throw new InventoryException('Uang muka ini sudah dibatalkan.');
            }
            if (Dec::isPositive($dp->applied_amount)) {
                throw new InventoryException('Uang muka sudah dipakai untuk faktur; tidak bisa dibatalkan.');
            }
            $this->cash->reverseFor($dp, "Batal {$dp->number}: {$reason}");
            $this->journal->reverseFor($dp, $reason);
            $dp->forceFill(['status' => 'void', 'voided_by' => Auth::id(), 'voided_at' => now(), 'void_reason' => $reason])->saveQuietly();
            AuditLogger::log('voided', $dp, "Uang muka {$dp->number} dibatalkan", ['status' => 'open'], ['status' => 'void'], $reason);

            return $dp;
        });
    }
}
