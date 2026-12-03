<?php

namespace App\Domain\Inventory;

use App\Domain\Accounting\AccountingPoster;
use App\Domain\Audit\AuditLogger;
use App\Domain\Settings\NumberSequence;
use App\Domain\Support\CurrentBusiness;
use App\Domain\Support\Dec;
use App\Domain\Support\TxDate;
use App\Models\StockTransfer;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Transfer antar gudang (bukan penjualan/pembelian):
 * 1. Pengajuan → 2. Persetujuan → 3. Pengiriman (gudang asal → gudang transit)
 * → 4. Penerimaan (transit → gudang tujuan) → 5. Rekonsiliasi selisih (hapus buku / kembalikan ke asal).
 * Perpindahan tidak mengubah HPP; hanya selisih yang dihapusbukukan yang mengurangi nilai persediaan.
 */
class StockTransferService
{
    public function __construct(private InventoryLedger $ledger) {}

    public function save(array $data, ?StockTransfer $transfer = null, bool $submit = false): StockTransfer
    {
        return DB::transaction(function () use ($data, $transfer, $submit) {
            if ($transfer && ! in_array($transfer->status, ['draft'], true)) {
                throw new InventoryException('Transfer yang sudah diajukan tidak dapat diubah.');
            }
            if ((int) $data['from_warehouse_id'] === (int) $data['to_warehouse_id']) {
                throw new InventoryException('Gudang asal dan tujuan tidak boleh sama.');
            }
            $transfer ??= new StockTransfer;
            $transfer->fill([
                'date' => TxDate::parse($data['date']),
                'from_warehouse_id' => $data['from_warehouse_id'],
                'to_warehouse_id' => $data['to_warehouse_id'],
                'notes' => $data['notes'] ?? null,
            ]);
            if (! $transfer->exists) {
                $transfer->number = NumberSequence::next('stock_transfer');
                $transfer->status = 'draft';
            }
            $transfer->save();
            $transfer->items()->delete();
            foreach ($data['items'] as $row) {
                $transfer->items()->create(['product_id' => $row['product_id'], 'qty_requested' => Dec::round($row['qty'], 4), 'notes' => $row['notes'] ?? null]);
            }

            return $submit ? $this->submit($transfer) : $transfer;
        });
    }

    public function submit(StockTransfer $transfer): StockTransfer
    {
        return $this->transition($transfer, ['draft'], function (StockTransfer $t) {
            $this->setStep($t, 'requested', 'requested');
            if (! CurrentBusiness::get()->setting('inventory_approval', true)) {
                $this->setStep($t, 'approved', 'approved'); // persetujuan dimatikan di pengaturan
            }
        }, 'Transfer diajukan');
    }

    public function approve(StockTransfer $transfer): StockTransfer
    {
        return $this->transition($transfer, ['requested'], fn ($t) => $this->setStep($t, 'approved', 'approved'), 'Transfer disetujui');
    }

    public function reject(StockTransfer $transfer, string $reason): StockTransfer
    {
        return $this->transition($transfer, ['requested'], function ($t) use ($reason) {
            $this->setStep($t, 'rejected', 'cancelled');
            $t->cancel_reason = $reason;
        }, 'Transfer ditolak', $reason);
    }

    public function cancel(StockTransfer $transfer, string $reason): StockTransfer
    {
        return $this->transition($transfer, ['draft', 'requested', 'approved'], function ($t) use ($reason) {
            $this->setStep($t, 'cancelled', 'cancelled');
            $t->cancel_reason = $reason;
        }, 'Transfer dibatalkan', $reason);
    }

    /** @param array<int, string> $sent item_id => qty dikirim */
    public function ship(StockTransfer $transfer, array $sent): StockTransfer
    {
        return $this->transition($transfer, ['approved'], function (StockTransfer $t) use ($sent) {
            $transit = InventoryLedger::transitWarehouse();
            $inputs = [];
            foreach ($t->items as $item) {
                $qty = Dec::round($sent[$item->id] ?? $item->qty_requested, 4);
                if (Dec::isNegative($qty) || Dec::cmp($qty, $item->qty_requested) > 0) {
                    throw new InventoryException("Qty kirim {$item->product->name} harus antara 0 dan {$item->qty_requested}.");
                }
                $item->update(['qty_sent' => $qty]);
                if (Dec::isPositive($qty)) {
                    $common = ['affectsCost' => false, 'date' => now(), 'reference' => $t, 'referenceNumber' => $t->number];
                    $inputs[] = new MovementInput($item->product_id, $t->from_warehouse_id, 'out', 'transfer_out', $qty, null, ...$common, reason: 'Kirim ke '.$t->toWarehouse->name);
                    $inputs[] = new MovementInput($item->product_id, $transit->id, 'in', 'transfer_in', $qty, '0', ...$common, reason: 'Dalam perjalanan dari '.$t->fromWarehouse->name);
                }
            }
            if ($inputs === []) {
                throw new InventoryException('Tidak ada barang yang dikirim.');
            }
            $this->ledger->post($inputs);
            $this->setStep($t, 'in_transit', 'shipped');
        }, 'Barang transfer dikirim');
    }

    /** @param array<int, string> $received item_id => qty diterima */
    public function receive(StockTransfer $transfer, array $received): StockTransfer
    {
        return $this->transition($transfer, ['in_transit'], function (StockTransfer $t) use ($received) {
            $transit = InventoryLedger::transitWarehouse();
            $inputs = [];
            $hasDiff = false;
            foreach ($t->items as $item) {
                $qty = Dec::round($received[$item->id] ?? $item->qty_sent, 4);
                if (Dec::isNegative($qty) || Dec::cmp($qty, $item->qty_sent ?? 0) > 0) {
                    throw new InventoryException("Qty diterima {$item->product->name} harus antara 0 dan {$item->qty_sent} (qty dikirim).");
                }
                $item->update(['qty_received' => $qty]);
                $hasDiff = $hasDiff || Dec::cmp($qty, $item->qty_sent ?? 0) !== 0;
                if (Dec::isPositive($qty)) {
                    $common = ['affectsCost' => false, 'date' => now(), 'reference' => $t, 'referenceNumber' => $t->number];
                    $inputs[] = new MovementInput($item->product_id, $transit->id, 'out', 'transfer_out', $qty, null, ...$common, reason: 'Diterima '.$t->toWarehouse->name);
                    $inputs[] = new MovementInput($item->product_id, $t->to_warehouse_id, 'in', 'transfer_in', $qty, '0', ...$common, reason: 'Transfer dari '.$t->fromWarehouse->name);
                }
            }
            $this->ledger->post($inputs);
            $this->setStep($t, $hasDiff ? 'received' : 'completed', 'received');
            if (! $hasDiff) {
                $this->setStep($t, 'completed', 'completed');
            }
        }, 'Barang transfer diterima');
    }

    /**
     * Rekonsiliasi selisih kirim vs terima.
     *
     * @param  array<int, string>  $actions  item_id => write_off | return_to_source
     */
    public function reconcile(StockTransfer $transfer, array $actions, string $note): StockTransfer
    {
        return $this->transition($transfer, ['received'], function (StockTransfer $t) use ($actions, $note) {
            $transit = InventoryLedger::transitWarehouse();
            $inputs = [];
            foreach ($t->items as $item) {
                $diff = Dec::sub($item->qty_sent ?? 0, $item->qty_received ?? 0);
                if (! Dec::isPositive($diff)) {
                    continue;
                }
                $action = $actions[$item->id] ?? throw new InventoryException("Pilih tindakan untuk selisih {$item->product->name}.");
                $common = ['date' => now(), 'reference' => $t, 'referenceNumber' => $t->number];
                if ($action === 'write_off') {
                    $inputs[] = new MovementInput($item->product_id, $transit->id, 'out', 'transfer_loss', $diff, null, ...$common, reason: 'Selisih transfer dihapusbukukan: '.$note);
                } elseif ($action === 'return_to_source') {
                    $neutral = $common + ['affectsCost' => false];
                    $inputs[] = new MovementInput($item->product_id, $transit->id, 'out', 'transfer_out', $diff, null, ...$neutral, reason: 'Selisih dikembalikan ke gudang asal');
                    $inputs[] = new MovementInput($item->product_id, $t->from_warehouse_id, 'in', 'transfer_in', $diff, '0', ...$neutral, reason: 'Pengembalian selisih transfer');
                } else {
                    throw new InventoryException('Tindakan selisih tidak valid.');
                }
                $item->update(['discrepancy_action' => $action]);
            }
            $this->ledger->post($inputs);
            app(AccountingPoster::class)->transferLoss($t);
            $t->reconcile_note = $note;
            $this->setStep($t, 'completed', 'completed');
        }, 'Selisih transfer direkonsiliasi', $note);
    }

    private function transition(StockTransfer $transfer, array $from, callable $fn, string $description, ?string $reason = null): StockTransfer
    {
        return DB::transaction(function () use ($transfer, $from, $fn, $description, $reason) {
            $t = StockTransfer::whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            if (! in_array($t->status, $from, true)) {
                throw new InventoryException('Status transfer sudah berubah ('.(StockTransfer::STATUSES[$t->status] ?? $t->status).'). Muat ulang halaman.');
            }
            $t->load('items.product', 'fromWarehouse', 'toWarehouse');
            $old = $t->status;
            $fn($t);
            $t->saveQuietly();
            AuditLogger::log('updated', $t, "{$description} ({$t->number})", ['status' => $old], ['status' => $t->status], $reason);

            return $t;
        });
    }

    private function setStep(StockTransfer $t, string $status, string $step): void
    {
        $t->status = $status;
        $t->{"{$step}_by"} = Auth::id();
        $t->{"{$step}_at"} = now();
    }
}
