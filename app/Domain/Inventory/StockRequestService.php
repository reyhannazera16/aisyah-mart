<?php

namespace App\Domain\Inventory;

use App\Domain\Audit\AuditLogger;
use App\Domain\Settings\NumberSequence;
use App\Domain\Support\Dec;
use App\Models\Product;
use App\Models\StockRequest;
use App\Models\StockRequestItem;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Permintaan barang antar gudang/cabang: gudang peminta mengajukan kebutuhan →
 * penanggung jawab stok menyetujui (memilih gudang pemasok & qty) → otomatis menjadi transfer stok
 * yang sudah disetujui, tinggal dikirim & diterima lewat alur transfer biasa.
 */
class StockRequestService
{
    public function __construct(private StockTransferService $transfers) {}

    public function save(array $data, ?StockRequest $req = null): StockRequest
    {
        return DB::transaction(function () use ($data, $req) {
            if ($req && ! in_array($req->status, ['draft', 'rejected'], true)) {
                throw new InventoryException('Permintaan yang sudah diajukan tidak dapat diubah.');
            }
            $req ??= new StockRequest;
            $req->fill(['date' => $data['date'], 'needed_date' => $data['needed_date'] ?? null, 'warehouse_id' => $data['warehouse_id'], 'notes' => $data['notes'] ?? null]);
            if (! $req->exists) {
                $req->number = NumberSequence::next('stock_request');
            }
            $req->forceFill(['status' => ! empty($data['submit']) ? 'submitted' : 'draft', 'reject_reason' => null])->save();
            $req->items()->delete();
            $products = Product::whereIn('id', array_column($data['items'], 'product_id'))->get()->keyBy('id');
            foreach ($data['items'] as $row) {
                $p = $products[$row['product_id']] ?? throw new InventoryException('Produk tidak ditemukan.');
                if (! $p->track_stock || in_array($p->type, ['service', 'bundle'], true)) {
                    throw new InventoryException("{$p->name} tidak dilacak stoknya.");
                }
                $req->items()->create(['product_id' => $p->id, 'qty' => Dec::round($row['qty'], 4), 'notes' => $row['notes'] ?? null]);
            }
            AuditLogger::log($req->wasRecentlyCreated ? 'created' : 'updated', $req, "Permintaan barang {$req->number} ".($req->status === 'submitted' ? 'diajukan' : 'disimpan'));

            return $req->fresh('items');
        });
    }

    public function submit(StockRequest $req): StockRequest
    {
        return $this->setStatus($req, ['draft'], 'submitted');
    }

    public function reject(StockRequest $req, string $reason): StockRequest
    {
        return $this->setStatus($req, ['submitted'], 'rejected', ['reject_reason' => $reason], $reason);
    }

    public function cancel(StockRequest $req): StockRequest
    {
        return $this->setStatus($req, ['draft', 'submitted', 'rejected'], 'cancelled');
    }

    /**
     * Setujui: tetapkan gudang pemasok & qty yang dipenuhi, lalu buat transfer (langsung disetujui).
     *
     * @param  array<int, string|float>  $approvedQty  [item_id => qty]
     */
    public function approve(StockRequest $req, int $sourceWarehouseId, array $approvedQty): StockRequest
    {
        return DB::transaction(function () use ($req, $sourceWarehouseId, $approvedQty) {
            $req = StockRequest::whereKey($req->id)->lockForUpdate()->with('items.product')->firstOrFail();
            if ($req->status !== 'submitted') {
                throw new InventoryException('Hanya permintaan yang sudah diajukan yang bisa disetujui.');
            }
            if ($sourceWarehouseId === (int) $req->warehouse_id) {
                throw new InventoryException('Gudang pemasok tidak boleh sama dengan gudang peminta.');
            }
            if ($req->created_by === Auth::id() && ! Auth::user()?->can('settings.manage')) {
                throw new InventoryException('Permintaan tidak boleh disetujui oleh pembuatnya sendiri.');
            }
            $lines = [];
            foreach ($req->items as $item) {
                $qty = Dec::round($approvedQty[$item->id] ?? $item->qty, 4);
                if (Dec::isNegative($qty) || Dec::cmp($qty, $item->qty) > 0) {
                    throw new InventoryException("Qty disetujui {$item->product->name} harus antara 0 dan {$item->qty}.");
                }
                StockRequestItem::whereKey($item->id)->update(['approved_qty' => $qty]);
                if (Dec::isPositive($qty)) {
                    $lines[] = ['product_id' => $item->product_id, 'qty' => $qty, 'notes' => $item->notes];
                }
            }
            if ($lines === []) {
                throw new InventoryException('Tidak ada barang yang disetujui. Gunakan "Tolak" bila permintaan tidak dipenuhi.');
            }
            $transfer = $this->transfers->save(['date' => now()->toDateString(), 'from_warehouse_id' => $sourceWarehouseId, 'to_warehouse_id' => $req->warehouse_id,
                'notes' => "Dari permintaan barang {$req->number}".($req->notes ? " — {$req->notes}" : ''), 'items' => $lines], null, true);
            if ($transfer->status === 'requested') {
                $transfer = $this->transfers->approve($transfer); // permintaan sudah disetujui; transfer tidak perlu disetujui dua kali
            }
            $req->forceFill(['status' => 'fulfilled', 'source_warehouse_id' => $sourceWarehouseId, 'approved_by' => Auth::id(), 'approved_at' => now(),
                'stock_transfer_id' => $transfer->id])->save();
            AuditLogger::log('updated', $req, "Permintaan barang {$req->number} disetujui → transfer {$transfer->number}", ['status' => 'submitted'], ['status' => 'fulfilled']);

            return $req;
        });
    }

    private function setStatus(StockRequest $req, array $from, string $to, array $extra = [], ?string $reason = null): StockRequest
    {
        if (! in_array($req->status, $from, true)) {
            throw new InventoryException('Aksi ini tidak berlaku untuk status permintaan sekarang.');
        }
        $old = $req->status;
        $req->forceFill(['status' => $to] + $extra)->save();
        AuditLogger::log('updated', $req, "Permintaan barang {$req->number}: ".StockRequest::STATUSES[$to], ['status' => $old], ['status' => $to], $reason);

        return $req;
    }
}
