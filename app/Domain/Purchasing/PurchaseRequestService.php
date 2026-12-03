<?php

namespace App\Domain\Purchasing;

use App\Domain\Audit\AuditLogger;
use App\Domain\Inventory\InventoryException;
use App\Domain\Settings\NumberSequence;
use App\Domain\Support\Dec;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRequestItem;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Permintaan pembelian (PR): staf mengajukan kebutuhan barang → disetujui atasan → dijadikan PO per supplier.
 */
class PurchaseRequestService
{
    public function __construct(private PurchasingService $purchasing) {}

    public function save(array $data, ?PurchaseRequest $pr = null): PurchaseRequest
    {
        return DB::transaction(function () use ($data, $pr) {
            if ($pr && ! in_array($pr->status, ['draft', 'rejected'], true)) {
                throw new InventoryException('Permintaan yang sudah diajukan tidak dapat diubah.');
            }
            if (empty($data['items'])) {
                throw new InventoryException('Tambahkan minimal satu barang.');
            }
            $pr ??= new PurchaseRequest;
            $pr->fill(['date' => $data['date'], 'needed_date' => $data['needed_date'] ?? null, 'warehouse_id' => $data['warehouse_id'], 'notes' => $data['notes'] ?? null]);
            if (! $pr->exists) {
                $pr->number = NumberSequence::next('purchase_request');
            }
            $pr->status = ! empty($data['submit']) ? 'submitted' : 'draft';
            $pr->reject_reason = null;
            $pr->save();
            $pr->items()->delete();
            $products = Product::whereIn('id', array_column($data['items'], 'product_id'))->get()->keyBy('id');
            foreach ($data['items'] as $row) {
                $product = $products[$row['product_id']] ?? throw new InventoryException('Produk tidak ditemukan.');
                $unitId = (int) ($row['unit_id'] ?? $product->base_unit_id);
                $conv = $unitId === (int) $product->base_unit_id ? '1' : (string) (ProductUnit::where(['product_id' => $product->id, 'unit_id' => $unitId])->value('conversion') ?? throw new InventoryException("Satuan tidak terdaftar untuk {$product->name}."));
                if (! Dec::isPositive((string) $row['qty'])) {
                    throw new InventoryException("Qty {$product->name} harus lebih dari 0.");
                }
                $pr->items()->create(['product_id' => $product->id, 'unit_id' => $unitId, 'qty' => Dec::round($row['qty'], 4), 'conversion' => $conv,
                    'supplier_id' => $row['supplier_id'] ?? null, 'notes' => $row['notes'] ?? null]);
            }
            AuditLogger::log($pr->wasRecentlyCreated ? 'created' : 'updated', $pr, "Permintaan pembelian {$pr->number} ".($pr->status === 'submitted' ? 'diajukan' : 'disimpan'));

            return $pr->fresh('items');
        });
    }

    public function decide(PurchaseRequest $pr, string $action, ?string $reason = null): PurchaseRequest
    {
        $allowed = ['submit' => ['draft'], 'approve' => ['submitted'], 'reject' => ['submitted'], 'cancel' => ['draft', 'submitted', 'approved']];
        if (! in_array($pr->status, $allowed[$action] ?? [], true)) {
            throw new InventoryException('Aksi ini tidak berlaku untuk status permintaan sekarang.');
        }
        if ($action === 'approve' && $pr->created_by === Auth::id() && ! Auth::user()?->can('settings.manage')) {
            throw new InventoryException('Permintaan tidak boleh disetujui oleh pembuatnya sendiri.');
        }
        $status = ['submit' => 'submitted', 'approve' => 'approved', 'reject' => 'rejected', 'cancel' => 'cancelled'][$action];
        $old = $pr->status;
        $pr->forceFill(['status' => $status] + ($action === 'approve' ? ['approved_by' => Auth::id(), 'approved_at' => now()] : [])
            + ($action === 'reject' ? ['reject_reason' => $reason] : []))->save();
        AuditLogger::log('updated', $pr, "Permintaan pembelian {$pr->number}: ".PurchaseRequest::STATUSES[$status], ['status' => $old], ['status' => $status], $reason);

        return $pr;
    }

    /**
     * Buat PO dari sisa permintaan yang disetujui, dikelompokkan per supplier (supplier per baris, atau supplier default).
     *
     * @return list<PurchaseOrder>
     */
    public function toPurchaseOrders(PurchaseRequest $pr, ?int $defaultSupplierId = null): array
    {
        return DB::transaction(function () use ($pr, $defaultSupplierId) {
            $pr = PurchaseRequest::whereKey($pr->id)->lockForUpdate()->with('items.product')->firstOrFail();
            if (! in_array($pr->status, ['approved', 'partial'], true)) {
                throw new InventoryException('Permintaan harus disetujui dulu sebelum dijadikan PO.');
            }
            $groups = [];
            foreach ($pr->items as $i) {
                $remaining = Dec::sub($i->qty, $i->ordered_qty, 4);
                if (! Dec::isPositive($remaining)) {
                    continue;
                }
                $supplier = $i->supplier_id ?? $defaultSupplierId ?? $i->product->suppliers()->where('is_primary', true)->value('supplier_id');
                if (! $supplier) {
                    throw new InventoryException("Pilih supplier untuk {$i->product->name}.");
                }
                $groups[$supplier][] = [$i, $remaining];
            }
            if ($groups === []) {
                throw new InventoryException('Semua barang di permintaan ini sudah dijadikan PO.');
            }
            $orders = [];
            foreach ($groups as $supplierId => $rows) {
                $po = $this->purchasing->savePo([
                    'supplier_id' => $supplierId, 'warehouse_id' => $pr->warehouse_id, 'date' => now()->toDateString(), 'expected_date' => $pr->needed_date?->toDateString(),
                    'notes' => "Dari permintaan {$pr->number}",
                    'items' => array_map(fn ($r) => ['product_id' => $r[0]->product_id, 'unit_id' => $r[0]->unit_id, 'qty' => $r[1],
                        'unit_price' => Dec::mul($r[0]->product->last_purchase_price ?: $r[0]->product->current_cost, $r[0]->conversion, 2), 'discount' => 0], $rows),
                ]);
                $po->forceFill(['purchase_request_id' => $pr->id])->saveQuietly();
                foreach ($rows as [$item, $qty]) {
                    PurchaseRequestItem::whereKey($item->id)->update(['ordered_qty' => Dec::add($item->ordered_qty, $qty, 4)]);
                }
                $orders[] = $po;
            }
            $pr->load('items');
            $done = $pr->items->every(fn ($i) => Dec::cmp($i->ordered_qty, $i->qty) >= 0);
            $pr->forceFill(['status' => $done ? 'ordered' : 'partial'])->save();
            AuditLogger::log('updated', $pr, "Permintaan {$pr->number} dijadikan PO: ".implode(', ', array_map(fn ($o) => $o->number, $orders)));

            return $orders;
        });
    }
}
