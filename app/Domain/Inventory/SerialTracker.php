<?php

namespace App\Domain\Inventory;

use App\Domain\Support\Dec;
use App\Models\Product;
use App\Models\ProductSerial;
use App\Models\SalesReturn;
use App\Models\SerialMovement;
use App\Models\StockMovement;

/**
 * Pelacakan nomor seri per unit. Dipanggil InventoryLedger untuk setiap pergerakan produk ber-nomor seri,
 * sehingga semua jalur stok (beli, jual, transfer, retur, produksi, opname, void) ikut tercatat.
 *
 *  Masuk  : nomor seri diisi pengguna; bila kosong → unit yang keluar lewat dokumen yang sama (kaki transfer)
 *           atau unit yang dijual pada faktur asal (retur penjualan); sisanya dibuatkan nomor otomatis.
 *  Keluar : nomor seri dipilih pengguna (wajib ada di gudang itu); bila kosong → unit yang masuk lewat dokumen
 *           yang sama (transit), lalu FIFO (paling lama di gudang).
 *  Void   : kebalikan persis dari unit yang dipakai pergerakan asal.
 */
class SerialTracker
{
    /** @param  list<string>|null  $serials */
    public function track(Product $product, StockMovement $movement, ?array $serials, ?StockMovement $reversed = null): void
    {
        $count = $this->unitCount($product, (string) $movement->qty);
        if ($reversed) {
            $units = ProductSerial::whereIn('id', SerialMovement::where('stock_movement_id', $reversed->id)->pluck('product_serial_id'))->lockForUpdate()->get();
            foreach ($units as $u) {
                $this->move($u, $movement);
            }

            return;
        }
        $serials = self::normalize($serials);
        if ($serials !== [] && count($serials) !== $count) {
            throw new InventoryException("{$product->name}: jumlah nomor seri (".count($serials).") harus sama dengan jumlah barang ({$count}).");
        }

        $movement->direction === 'in'
            ? $this->trackIn($product, $movement, $serials, $count)
            : $this->trackOut($product, $movement, $serials, $count);
    }

    /** @return list<string> */
    public static function normalize(?array $serials): array
    {
        $out = [];
        foreach ($serials ?? [] as $s) {
            $s = mb_strtoupper(trim(preg_replace('/\s+/', ' ', (string) $s)));
            if ($s !== '') {
                $out[mb_strtolower($s)] = mb_substr($s, 0, 100);
            }
        }

        return array_values($out);
    }

    /**
     * Kumpulkan nomor seri dari baris input (items.*.serials) per produk.
     *
     * @return array<int, list<string>>
     */
    public static function pool(array $items): array
    {
        $pool = [];
        foreach ($items as $row) {
            $serials = is_string($row['serials'] ?? null) ? preg_split('/[
,;]+/', $row['serials']) : ($row['serials'] ?? []);
            if (! empty($row['product_id']) && $serials) {
                $pool[(int) $row['product_id']] = array_merge($pool[(int) $row['product_id']] ?? [], self::normalize($serials));
            }
        }

        return $pool;
    }

    /** Ambil nomor seri untuk satu pergerakan dari pool (null bila pengguna tidak mengisi untuk produk ini). */
    public static function take(array &$pool, int $productId, string $qty): ?array
    {
        if (empty($pool[$productId])) {
            return null;
        }
        $n = max(1, (int) Dec::round($qty, 0));

        return array_splice($pool[$productId], 0, $n);
    }

    private function trackIn(Product $product, StockMovement $m, array $serials, int $count): void
    {
        if ($serials !== []) {
            $existing = ProductSerial::where('product_id', $product->id)->whereIn('serial', $serials)->lockForUpdate()->get()->keyBy(fn ($s) => mb_strtoupper($s->serial));
            foreach ($serials as $s) {
                $unit = $existing[$s] ?? null;
                if ($unit && $unit->status === 'in_stock') {
                    throw new InventoryException("Nomor seri {$s} ({$product->name}) masih tercatat ada di stok.");
                }
                $this->move($unit ?? $this->create($product, $s, $m, false), $m);
            }

            return;
        }
        // unit yang keluar lewat dokumen yang sama (transfer: gudang asal → transit → tujuan)
        $units = $this->outFromSameDocument($product, $m, $count);
        if ($units->count() < $count && $m->reference_type === (new SalesReturn)->getMorphClass()) {
            $return = SalesReturn::find($m->reference_id);
            $units = $units->concat(ProductSerial::where('product_id', $product->id)->where('status', 'out')
                ->where('last_reference_type', $return?->sale?->getMorphClass())->where('last_reference_id', $return?->sale_id)
                ->whereNotIn('id', $units->pluck('id'))->orderBy('id')->limit($count - $units->count())->lockForUpdate()->get());
        }
        foreach ($units as $u) {
            $this->move($u, $m);
        }
        for ($i = $units->count() + 1; $i <= $count; $i++) {
            $this->move($this->create($product, $this->generate($product, $m, $i), $m, true), $m);
        }
    }

    private function trackOut(Product $product, StockMovement $m, array $serials, int $count): void
    {
        if ($serials !== []) {
            $units = ProductSerial::where('product_id', $product->id)->whereIn('serial', $serials)->lockForUpdate()->get()->keyBy(fn ($s) => mb_strtoupper($s->serial));
            foreach ($serials as $s) {
                $unit = $units[$s] ?? throw new InventoryException("Nomor seri {$s} tidak terdaftar untuk {$product->name}.");
                if ($unit->status !== 'in_stock' || (int) $unit->warehouse_id !== (int) $m->warehouse_id) {
                    throw new InventoryException("Nomor seri {$s} tidak ada di gudang ini (".($unit->status === 'out' ? 'sudah keluar' : 'di gudang lain').').');
                }
                $this->move($unit, $m);
            }

            return;
        }
        $units = ProductSerial::where('product_id', $product->id)->where('status', 'in_stock')->where('warehouse_id', $m->warehouse_id)
            ->orderByRaw('(last_reference_type = ? and last_reference_id = ?) desc', [$m->reference_type, $m->reference_id])
            ->orderBy('first_in_at')->orderBy('id')->limit($count)->lockForUpdate()->get();
        // stok lama sebelum nomor seri diaktifkan tidak punya nomor: unit tersebut keluar tanpa nomor
        foreach ($units as $u) {
            $this->move($u, $m);
        }
    }

    private function outFromSameDocument(Product $product, StockMovement $m, int $count)
    {
        if (! $m->reference_type) {
            return collect();
        }

        return ProductSerial::where('product_id', $product->id)->where('status', 'out')
            ->where('last_reference_type', $m->reference_type)->where('last_reference_id', $m->reference_id)
            ->orderBy('id')->limit($count)->lockForUpdate()->get();
    }

    private function create(Product $product, string $serial, StockMovement $m, bool $generated): ProductSerial
    {
        return ProductSerial::create(['product_id' => $product->id, 'serial' => $serial, 'status' => 'out', 'unit_cost' => $m->unit_cost,
            'is_generated' => $generated, 'first_in_at' => $m->date]);
    }

    private function move(ProductSerial $unit, StockMovement $m): void
    {
        $in = $m->direction === 'in';
        $unit->forceFill([
            'status' => $in ? 'in_stock' : 'out', 'warehouse_id' => $in ? $m->warehouse_id : null,
            'unit_cost' => $in && Dec::isPositive((string) $m->unit_cost) && $m->affects_cost ? $m->unit_cost : $unit->unit_cost,
            'first_in_at' => $unit->first_in_at ?? $m->date,
            'last_reference_type' => $m->reference_type, 'last_reference_id' => $m->reference_id, 'last_reference_number' => $m->reference_number, 'last_type' => $m->type,
        ])->save();
        SerialMovement::create(['product_serial_id' => $unit->id, 'stock_movement_id' => $m->id, 'direction' => $m->direction, 'warehouse_id' => $m->warehouse_id,
            'type' => $m->type, 'reference_type' => $m->reference_type, 'reference_id' => $m->reference_id, 'reference_number' => $m->reference_number, 'date' => $m->date]);
    }

    private function generate(Product $product, StockMovement $m, int $i): string
    {
        $base = mb_strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $product->sku) ?: 'SN').'-'.$m->id.'-'.str_pad((string) $i, 3, '0', STR_PAD_LEFT);

        return mb_substr($base, 0, 100);
    }

    private function unitCount(Product $product, string $qty): int
    {
        if (Dec::cmp(Dec::round($qty, 0), $qty) !== 0) {
            throw new InventoryException("{$product->name} memakai nomor seri: jumlahnya harus bilangan bulat dalam satuan dasar.");
        }

        return (int) Dec::round($qty, 0);
    }
}
