<?php

namespace App\Domain\Inventory;

use App\Domain\Accounting\AccountingPoster;
use App\Domain\Audit\AuditLogger;
use App\Domain\Settings\NumberSequence;
use App\Domain\Support\CurrentBusiness;
use App\Domain\Support\Dec;
use App\Domain\Support\TxDate;
use App\Models\Product;
use App\Models\StockOpname;
use App\Models\WarehouseStock;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Stock opname: snapshot stok sistem → input stok fisik → ajukan → setujui (posting penyesuaian ke ledger).
 * Selisih = fisik − stok sistem saat opname dibuat (barang yang bergerak setelah snapshot tidak ikut terkoreksi).
 */
class StockOpnameService
{
    public function __construct(private InventoryLedger $ledger) {}

    /** @param array{warehouse_id:int, date:string, notes?:string, category_id?:int|null, product_ids?:list<int>, only_with_stock?:bool} $data */
    public function create(array $data): StockOpname
    {
        return DB::transaction(function () use ($data) {
            $opname = StockOpname::create([
                'number' => NumberSequence::next('stock_opname'),
                'date' => TxDate::parse($data['date']),
                'warehouse_id' => $data['warehouse_id'],
                'notes' => $data['notes'] ?? null,
            ]);
            $opname->forceFill(['status' => 'draft'])->saveQuietly();

            $stocks = WarehouseStock::where('warehouse_id', $data['warehouse_id'])->pluck('qty', 'product_id');
            $products = Product::query()
                ->where('track_stock', true)->where('has_variants', false)->whereIn('type', ['goods', 'raw_material'])->where('is_active', true)
                ->when($data['product_ids'] ?? null, fn ($q, $ids) => $q->whereIn('id', $ids))
                ->when($data['category_id'] ?? null, fn ($q, $c) => $q->where('category_id', $c))
                ->when(! empty($data['only_with_stock']), fn ($q) => $q->whereIn('id', $stocks->filter(fn ($v) => (float) $v != 0)->keys()))
                ->orderBy('name')->get(['id', 'current_cost', 'last_purchase_price']);

            if ($products->isEmpty()) {
                throw new InventoryException('Tidak ada produk yang cocok untuk dihitung.');
            }
            foreach ($products as $p) {
                $opname->items()->create([
                    'product_id' => $p->id,
                    'system_qty' => (string) ($stocks[$p->id] ?? 0),
                    'unit_cost' => Dec::isPositive($p->current_cost) ? $p->current_cost : $p->last_purchase_price,
                ]);
            }

            return $opname;
        });
    }

    /** @param array<int, array{physical_qty: string|null, notes?: string|null}> $counts item_id => data */
    public function saveCounts(StockOpname $opname, array $counts): StockOpname
    {
        return DB::transaction(function () use ($opname, $counts) {
            $opname = StockOpname::whereKey($opname->id)->lockForUpdate()->firstOrFail();
            if ($opname->status !== 'draft') {
                throw new InventoryException('Opname sudah diajukan; hasil hitung tidak dapat diubah.');
            }
            $total = '0';
            foreach ($opname->items as $item) {
                if (array_key_exists($item->id, $counts)) {
                    $physical = $counts[$item->id]['physical_qty'];
                    $diff = $physical === null || $physical === '' ? '0' : Dec::sub($physical, $item->system_qty);
                    $item->update([
                        'physical_qty' => $physical === '' ? null : $physical,
                        'difference' => $diff,
                        'difference_value' => Dec::mul($diff, $item->unit_cost, 2),
                        'notes' => $counts[$item->id]['notes'] ?? $item->notes,
                    ]);
                }
                $total = Dec::add($total, $item->difference_value, 2);
            }
            $opname->forceFill(['total_difference_value' => $total])->saveQuietly();

            return $opname;
        });
    }

    public function submit(StockOpname $opname): StockOpname
    {
        $opname = DB::transaction(function () use ($opname) {
            $o = StockOpname::whereKey($opname->id)->lockForUpdate()->firstOrFail();
            if ($o->status !== 'draft') {
                throw new InventoryException('Opname ini sudah diajukan.');
            }
            $missing = $o->items()->whereNull('physical_qty')->count();
            if ($missing > 0) {
                throw new InventoryException("Masih ada {$missing} barang yang belum diisi stok fisiknya. Isi 0 jika barang tidak ada.");
            }
            $o->forceFill(['status' => 'submitted', 'submitted_by' => Auth::id(), 'submitted_at' => now()])->saveQuietly();
            AuditLogger::log('updated', $o, "Stock opname {$o->number} diajukan", ['status' => 'draft'], ['status' => 'submitted']);

            return $o;
        });

        if (! CurrentBusiness::get()->setting('inventory_approval', true)) {
            return $this->approve($opname);
        }

        return $opname;
    }

    public function approve(StockOpname $opname): StockOpname
    {
        return DB::transaction(function () use ($opname) {
            $o = StockOpname::whereKey($opname->id)->lockForUpdate()->firstOrFail();
            if ($o->status !== 'submitted') {
                throw new InventoryException('Opname belum diajukan atau sudah diproses.');
            }
            $o->load('items.product');
            $inputs = [];
            foreach ($o->items as $item) {
                $diff = (string) $item->difference;
                if (Dec::isZero($diff)) {
                    continue;
                }
                $common = ['date' => now(), 'reference' => $o, 'referenceNumber' => $o->number, 'reason' => 'Selisih stock opname'.($item->notes ? ': '.$item->notes : '')];
                $inputs[] = Dec::isPositive($diff)
                    ? new MovementInput($item->product_id, $o->warehouse_id, 'in', 'opname_in', $diff, $this->costForSurplus($item->product, (string) $item->unit_cost), ...$common)
                    : new MovementInput($item->product_id, $o->warehouse_id, 'out', 'opname_out', Dec::neg($diff), null, ...$common);
            }
            $movements = $this->ledger->post($inputs);

            $total = Dec::sum(array_map(fn ($m) => $m->direction === 'in' ? $m->total_cost : Dec::neg($m->total_cost, 2), $movements));
            $o->forceFill(['status' => 'approved', 'approved_by' => Auth::id(), 'approved_at' => now(), 'total_difference_value' => $total])->saveQuietly();
            app(AccountingPoster::class)->stockOpname($o);
            AuditLogger::log('posted', $o, "Stock opname {$o->number} disetujui & diposting", ['status' => 'submitted'], ['status' => 'approved', 'adjustments' => count($inputs), 'value' => $total]);

            return $o;
        });
    }

    public function reject(StockOpname $opname, string $reason): StockOpname
    {
        return DB::transaction(function () use ($opname, $reason) {
            $o = StockOpname::whereKey($opname->id)->lockForUpdate()->firstOrFail();
            if ($o->status !== 'submitted') {
                throw new InventoryException('Hanya opname yang menunggu persetujuan yang dapat ditolak.');
            }
            // dikembalikan ke penghitungan agar bisa diperbaiki
            $o->forceFill(['status' => 'draft', 'reject_reason' => $reason, 'submitted_by' => null, 'submitted_at' => null])->saveQuietly();
            AuditLogger::log('updated', $o, "Stock opname {$o->number} dikembalikan untuk dihitung ulang", ['status' => 'submitted'], ['status' => 'draft'], $reason);

            return $o;
        });
    }

    /** Kelebihan stok dinilai di HPP saat ini (fallback harga beli terakhir) agar HPP rata-rata tidak terdistorsi. */
    private function costForSurplus(Product $product, string $snapshotCost): string
    {
        return Dec::isPositive($product->current_cost) ? (string) $product->current_cost : (Dec::isPositive($product->last_purchase_price) ? (string) $product->last_purchase_price : $snapshotCost);
    }
}
