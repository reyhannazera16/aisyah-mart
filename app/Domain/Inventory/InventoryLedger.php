<?php

namespace App\Domain\Inventory;

use App\Domain\Realtime\Realtime;
use App\Domain\Support\CurrentBusiness;
use App\Domain\Support\Dec;
use App\Models\Business;
use App\Models\InventoryCostLayer;
use App\Models\Product;
use App\Models\ProductCostHistory;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * SATU-SATUNYA jalur perubahan stok & HPP.
 *
 * - Semua perubahan ditulis ke stock_movements (append-only) dalam transaksi DB yang sama.
 * - Baris produk dikunci (SELECT ... FOR UPDATE, urut id) → transaksi bersamaan pada produk yang sama diserialkan, bebas deadlock.
 * - HPP per produk per bisnis:
 *     Moving average : avg = (nilai lama + nilai masuk) / (qty lama + qty masuk); keluar dinilai avg saat itu.
 *     FIFO           : setiap masuk membentuk layer; keluar mengonsumsi layer terlama.
 * - Transfer antar gudang (affectsCost=false) tidak mengubah qty total, nilai, maupun HPP.
 * - Koreksi tidak menghapus histori: reverse() membuat movement pembalik di nilai asal.
 */
class InventoryLedger
{
    private ?Business $business = null;

    /**
     * @param  list<MovementInput>  $inputs
     * @return list<StockMovement>
     */
    public function post(array $inputs): array
    {
        $this->assertInTransaction();
        if ($inputs === []) {
            return [];
        }

        $products = $this->lockProducts(array_map(fn (MovementInput $i) => $i->productId, $inputs));
        $results = [];
        foreach ($inputs as $input) {
            $results[] = $this->apply($products[$input->productId], $input);
        }

        return $results;
    }

    /**
     * Membuat movement pembalik untuk movement yang sudah diposting (void/batal) di nilai aslinya.
     */
    public function reverse(StockMovement $original, string $reason): StockMovement
    {
        $this->assertInTransaction();
        $original = StockMovement::whereKey($original->id)->lockForUpdate()->firstOrFail();
        if ($original->is_reversed) {
            throw new InventoryException('Pergerakan stok ini sudah pernah dibatalkan.');
        }
        if ($original->reversal_of_id) {
            throw new InventoryException('Pembatalan tidak dapat dibatalkan lagi.');
        }

        $product = $this->lockProducts([$original->product_id])[$original->product_id];
        $input = new MovementInput(
            productId: $original->product_id,
            warehouseId: $original->warehouse_id,
            direction: $original->direction === 'in' ? 'out' : 'in',
            type: 'reversal',
            qty: (string) $original->qty,
            unitCost: (string) $original->unit_cost,
            affectsCost: $original->affects_cost,
            date: now(),
            reference: $original->reference_type ? $original->reference : null,
            referenceNumber: $original->reference_number,
            reason: $reason,
            fixedTotalCost: (string) $original->total_cost,
            reversalOfId: $original->id,
        );

        $movement = $this->apply($product, $input, $original);
        $original->forceFill(['is_reversed' => true])->saveQuietly();

        return $movement;
    }

    /** Stok tersedia suatu produk di gudang (tanpa lock, untuk tampilan). */
    public static function available(int $productId, int $warehouseId): string
    {
        return (string) (DB::table('warehouse_stocks')->where(['product_id' => $productId, 'warehouse_id' => $warehouseId])->value('qty') ?? '0');
    }

    /** Gudang virtual untuk barang dalam perjalanan (transfer). */
    public static function transitWarehouse(): Warehouse
    {
        return Warehouse::firstOrCreate(['is_transit' => true], ['code' => 'TRANSIT', 'name' => 'Dalam Perjalanan (transfer)', 'is_active' => true]);
    }

    // ---------------------------------------------------------------------------------------

    private function apply(Product $product, MovementInput $in, ?StockMovement $reversed = null): StockMovement
    {
        $this->validate($product, $in);
        $method = $this->business()->costing_method;
        $qty = Dec::round($in->qty, 4);

        $ws = $this->lockWarehouseStock($product, $in->warehouseId);
        $whBefore = (string) $ws->qty;
        $whAfter = $in->direction === 'in' ? Dec::add($whBefore, $qty) : Dec::sub($whBefore, $qty);

        if ($in->direction === 'out' && Dec::isNegative($whAfter) && ! $this->allowNegative()) {
            throw new InventoryException(sprintf(
                'Stok %s di gudang tidak cukup. Tersedia %s, dibutuhkan %s.',
                $product->name, rtrim(rtrim($whBefore, '0'), '.') ?: '0', rtrim(rtrim($qty, '0'), '.')
            ));
        }

        $qtyBefore = (string) $product->stock_qty;
        $valueBefore = (string) $product->stock_value;
        $avgBefore = (string) $product->current_cost;
        $qtyAfter = $qtyBefore;
        $valueAfter = $valueBefore;
        $layerOps = null;

        if (! $in->affectsCost) {
            // perpindahan antar gudang: nilai informatif di HPP saat ini
            $unitCost = $avgBefore;
            $total = Dec::mul($qty, $avgBefore, 2);
        } elseif ($in->direction === 'in') {
            $unitCost = Dec::round($in->unitCost ?? '0', 4);
            $total = $in->fixedTotalCost !== null ? Dec::round($in->fixedTotalCost, 2) : Dec::mul($qty, $unitCost, 2);
            $qtyAfter = Dec::add($qtyBefore, $qty);
            $valueAfter = Dec::cmp($qtyBefore, 0) <= 0 && $method === 'moving_average'
                ? Dec::mul($qtyAfter, Dec::div($total, $qty, 4), 2)   // stok kosong/minus: HPP baru = harga masuk
                : Dec::add($valueBefore, $total, 2);
            $layerOps = $method === 'fifo'
                ? ($reversed ? ['restore' => $reversed->id] : ['create' => true])
                : null;
        } else {
            $qtyAfter = Dec::sub($qtyBefore, $qty);
            if ($method === 'fifo' && ! ($reversed && $reversed->direction === 'in')) {
                [$total, $layerOps] = $this->planFifoConsumption($product, $qty, $avgBefore);
            } elseif ($method === 'fifo') {
                // pembatalan barang masuk: kurangi layer milik movement asal
                $layer = InventoryCostLayer::where('stock_movement_id', $reversed->id)->lockForUpdate()->first();
                if (! $layer || Dec::cmp($layer->qty_remaining, $qty) < 0) {
                    throw new InventoryException("Barang dari transaksi {$reversed->reference_number} sudah terpakai/terjual, sehingga tidak bisa dibatalkan. Gunakan barang keluar (retur) sebagai gantinya.");
                }
                $total = Dec::round($in->fixedTotalCost, 2);
                $layerOps = ['reduce' => $layer];
            } elseif ($in->fixedTotalCost !== null) {
                $total = Dec::round($in->fixedTotalCost, 2);
            } elseif (Dec::isZero($qtyAfter)) {
                $total = Dec::round($valueBefore, 2); // habiskan nilai agar tidak ada sisa pembulatan
            } else {
                $total = Dec::mul($qty, $avgBefore, 2);
            }
            $valueAfter = Dec::isZero($qtyAfter) ? '0.00' : Dec::sub($valueBefore, $total, 2);
            $unitCost = Dec::div($total, $qty, 4);
        }

        $avgAfter = Dec::isPositive($qtyAfter) ? Dec::div($valueAfter, $qtyAfter, 4) : ($in->direction === 'in' && $in->affectsCost ? $unitCost : $avgBefore);

        $movement = StockMovement::create([
            'business_id' => $product->business_id,
            'product_id' => $product->id,
            'warehouse_id' => $in->warehouseId,
            'date' => $in->date ?? now(),
            'direction' => $in->direction,
            'type' => $in->type,
            'qty' => $qty,
            'unit_cost' => $unitCost,
            'total_cost' => $total,
            'affects_cost' => $in->affectsCost,
            'warehouse_qty_before' => $whBefore,
            'warehouse_qty_after' => $whAfter,
            'product_qty_after' => $qtyAfter,
            'product_value_after' => $valueAfter,
            'avg_cost_after' => $avgAfter,
            'reference_type' => $in->reference?->getMorphClass(),
            'reference_id' => $in->reference?->getKey(),
            'reference_number' => $in->referenceNumber,
            'reversal_of_id' => $in->reversalOfId,
            'reason' => $in->reason,
            'created_by' => Auth::id(),
        ]);

        $this->applyLayerOps($product, $movement, $layerOps);

        if ($product->use_serial) {
            app(SerialTracker::class)->track($product, $movement, $in->serials, $reversed);
        }

        DB::table('warehouse_stocks')->where('id', $ws->id)->update(['qty' => $whAfter, 'last_movement_at' => now(), 'updated_at' => now()]);
        $ws->setRawAttributes(array_merge($ws->getAttributes(), ['qty' => $whAfter]));

        if ($in->affectsCost) {
            DB::table('products')->where('id', $product->id)->update([
                'stock_qty' => $qtyAfter, 'stock_value' => $valueAfter, 'current_cost' => $avgAfter, 'updated_at' => now(),
            ]);
            $product->setRawAttributes(array_merge($product->getAttributes(), ['stock_qty' => $qtyAfter, 'stock_value' => $valueAfter, 'current_cost' => $avgAfter]));

            ProductCostHistory::create([
                'business_id' => $product->business_id, 'product_id' => $product->id, 'stock_movement_id' => $movement->id, 'method' => $method,
                'qty_before' => $qtyBefore, 'cost_before' => $avgBefore, 'qty_after' => $qtyAfter, 'cost_after' => $avgAfter, 'value_after' => $valueAfter,
            ]);
        }
        // layar kasir lain memperbarui angka stok produk ini tanpa muat ulang
        Realtime::emit('stock.changed', null, ['products' => [$product->id], 'warehouse_id' => $in->warehouseId, 'stock' => (string) $qtyAfter]);

        return $movement;
    }

    private function validate(Product $product, MovementInput $in): void
    {
        if (! in_array($in->direction, ['in', 'out'], true)) {
            throw new InventoryException('Arah pergerakan stok tidak valid.');
        }
        if (! Dec::isPositive($in->qty)) {
            throw new InventoryException("Jumlah untuk {$product->name} harus lebih dari 0.");
        }
        if (! $product->track_stock || $product->has_variants || in_array($product->type, ['service', 'bundle'], true)) {
            throw new InventoryException("{$product->name} tidak dilacak stoknya (jasa/paket/produk induk varian).");
        }
        if ($in->direction === 'in' && $in->affectsCost && ($in->unitCost === null || Dec::isNegative($in->unitCost))) {
            throw new InventoryException("HPP/harga beli untuk {$product->name} wajib diisi dan tidak boleh minus.");
        }
        $warehouse = Warehouse::find($in->warehouseId);
        if (! $warehouse) {
            throw new InventoryException('Gudang tidak ditemukan.');
        }
        $locked = $this->business()->locked_until;
        if ($locked && $in->date && $in->date->format('Y-m-d') <= $locked->format('Y-m-d') && ! $in->reversalOfId) {
            throw new InventoryException('Periode sampai '.$locked->format('d/m/Y').' sudah ditutup. Gunakan tanggal setelahnya.');
        }
    }

    /** @return array{0: string, 1: array} */
    private function planFifoConsumption(Product $product, string $qty, string $fallbackCost): array
    {
        $layers = InventoryCostLayer::where('product_id', $product->id)->where('qty_remaining', '>', 0)
            ->orderBy('date')->orderBy('id')->lockForUpdate()->get();

        $remaining = $qty;
        $totalPrecise = '0';
        $plan = [];
        foreach ($layers as $layer) {
            if (! Dec::isPositive($remaining)) {
                break;
            }
            $take = Dec::min($remaining, $layer->qty_remaining);
            $plan[] = [$layer, $take];
            $totalPrecise = Dec::add($totalPrecise, Dec::mul($take, $layer->unit_cost, 6), 6);
            $remaining = Dec::sub($remaining, $take);
        }
        if (Dec::isPositive($remaining)) {
            // stok minus diizinkan: sisa dinilai di HPP terakhir
            $totalPrecise = Dec::add($totalPrecise, Dec::mul($remaining, $fallbackCost, 6), 6);
        }

        return [Dec::round($totalPrecise, 2), ['consume' => $plan]];
    }

    private function applyLayerOps(Product $product, StockMovement $movement, ?array $ops): void
    {
        if (! $ops) {
            return;
        }
        if (isset($ops['create'])) {
            InventoryCostLayer::create([
                'business_id' => $product->business_id, 'product_id' => $product->id, 'stock_movement_id' => $movement->id,
                'date' => $movement->date, 'qty_in' => $movement->qty, 'qty_remaining' => $movement->qty, 'unit_cost' => Dec::div($movement->total_cost, $movement->qty, 4),
            ]);
        }
        if (isset($ops['consume'])) {
            foreach ($ops['consume'] as [$layer, $take]) {
                $layer->update(['qty_remaining' => Dec::sub($layer->qty_remaining, $take)]);
                DB::table('stock_movement_layer_consumptions')->insert([
                    'stock_movement_id' => $movement->id, 'inventory_cost_layer_id' => $layer->id, 'qty' => $take, 'unit_cost' => $layer->unit_cost,
                ]);
            }
        }
        if (isset($ops['reduce'])) {
            $ops['reduce']->update(['qty_remaining' => Dec::sub($ops['reduce']->qty_remaining, $movement->qty)]);
        }
        if (isset($ops['restore'])) {
            // pembatalan barang keluar: kembalikan qty ke layer yang dulu dikonsumsi
            $consumed = DB::table('stock_movement_layer_consumptions')->where('stock_movement_id', $ops['restore'])->get();
            foreach ($consumed as $c) {
                $layer = InventoryCostLayer::whereKey($c->inventory_cost_layer_id)->lockForUpdate()->first();
                $layer?->update(['qty_remaining' => Dec::add($layer->qty_remaining, $c->qty)]);
            }
            $restored = Dec::sum($consumed->pluck('qty'), 4);
            $extra = Dec::sub($movement->qty, $restored);
            if (Dec::isPositive($extra)) { // bagian yang dulu keluar saat stok minus → layer baru
                InventoryCostLayer::create([
                    'business_id' => $product->business_id, 'product_id' => $product->id, 'stock_movement_id' => $movement->id,
                    'date' => $movement->date, 'qty_in' => $extra, 'qty_remaining' => $extra, 'unit_cost' => $movement->unit_cost,
                ]);
            }
        }
    }

    /** @return array<int, Product> */
    private function lockProducts(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        sort($ids);
        $products = Product::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        foreach ($ids as $id) {
            if (! $products->has($id)) {
                throw new InventoryException('Produk tidak ditemukan.');
            }
        }

        return $products->all();
    }

    private function lockWarehouseStock(Product $product, int $warehouseId): WarehouseStock
    {
        DB::table('warehouse_stocks')->insertOrIgnore([
            'business_id' => $product->business_id, 'product_id' => $product->id, 'warehouse_id' => $warehouseId,
            'qty' => 0, 'min_stock' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return WarehouseStock::where(['product_id' => $product->id, 'warehouse_id' => $warehouseId])->lockForUpdate()->firstOrFail();
    }

    private function business(): Business
    {
        return $this->business ??= Business::findOrFail(CurrentBusiness::id());
    }

    private static bool $forceNegative = false;

    /**
     * Jalankan dengan stok minus diizinkan sementara — dipakai saat menyinkronkan transaksi kasir offline:
     * barang sudah keluar secara fisik, jadi penjualan tidak boleh hilang hanya karena stok sistem kurang.
     */
    public static function allowNegativeDuring(callable $fn): mixed
    {
        $prev = self::$forceNegative;
        self::$forceNegative = true;
        try {
            return $fn();
        } finally {
            self::$forceNegative = $prev;
        }
    }

    private function allowNegative(): bool
    {
        return self::$forceNegative || (bool) $this->business()->setting('allow_negative_stock', false);
    }

    private function assertInTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('InventoryLedger harus dipanggil di dalam DB::transaction().');
        }
    }
}
