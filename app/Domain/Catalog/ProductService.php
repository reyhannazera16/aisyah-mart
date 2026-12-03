<?php

namespace App\Domain\Catalog;

use App\Domain\Audit\AuditLogger;
use App\Models\Product;
use App\Models\ProductPriceHistory;
use App\Models\ProductUnit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Menyimpan produk beserta satuan, harga per level, supplier, varian, dan isi bundle secara atomik.
 * HPP (current_cost) dan stok TIDAK diubah di sini — hanya oleh Inventory/HPP Engine.
 */
class ProductService
{
    private const CORE = ['sku', 'name', 'type', 'category_id', 'brand_id', 'base_unit_id', 'description', 'last_purchase_price',
        'selling_price', 'min_stock', 'max_stock', 'rack_location', 'track_stock', 'container_product_id', 'is_purchasable', 'is_sellable', 'show_in_pos',
        'use_serial', 'purchase_tax_rate', 'sales_tax_rate', 'is_active'];

    private const BOOL_DEFAULTS = ['track_stock' => true, 'is_purchasable' => true, 'is_sellable' => true, 'show_in_pos' => true, 'use_serial' => false, 'is_active' => true];

    public function save(array $data, ?Product $product = null, ?UploadedFile $image = null, bool $canUpdatePrice = true): Product
    {
        return DB::transaction(function () use ($data, $product, $image, $canUpdatePrice) {
            $core = Arr::only($data, self::CORE);

            // Nilai yang tidak dikirim: pakai nilai lama (ubah) atau default (baru); angka kosong = 0
            foreach (self::BOOL_DEFAULTS as $key => $default) {
                $core[$key] = array_key_exists($key, $core) ? (bool) $core[$key] : ($product ? (bool) $product->{$key} : $default);
            }
            foreach (['last_purchase_price', 'min_stock', 'max_stock', 'purchase_tax_rate', 'sales_tax_rate'] as $key) {
                if (array_key_exists($key, $core) ? ($core[$key] === null || $core[$key] === '') : $product === null) {
                    $core[$key] = 0;
                }
            }
            if ($core['type'] === 'service') {
                $core['track_stock'] = false;
            }
            if ($core['type'] === 'bundle') {
                $core['track_stock'] = false; // stok bundle mengikuti komponennya
            }
            if (array_key_exists('container_product_id', $core) && ($core['container_product_id'] === '' || $core['type'] !== 'goods' || ! $core['track_stock'])) {
                $core['container_product_id'] = null; // tukar wadah hanya untuk barang yang dilacak stoknya
            }

            $oldSelling = $product?->selling_price;
            $oldPurchase = $product?->last_purchase_price;

            if ($product && ! $canUpdatePrice) {
                unset($core['selling_price']);
                unset($data['prices']);
            }

            $product ??= new Product;
            $product->fill($core);
            $product->has_variants = ! empty($data['variants']);
            $product->save();
            $product->refresh(); // muat nilai default kolom dari database

            if ($image) {
                $this->storeImage($product, $image);
            }

            $this->syncUnits($product, $data['units'] ?? []);
            if (array_key_exists('prices', $data)) {
                $this->syncPrices($product, $data['prices'] ?? []);
            }
            $this->syncSuppliers($product, $data['suppliers'] ?? []);
            $this->syncBundle($product, $core['type'] === 'bundle' ? ($data['bundle_items'] ?? []) : []);
            $this->syncVariants($product, $data['variants'] ?? []);

            if ($oldSelling !== null && bccomp((string) $oldSelling, (string) $product->selling_price, 2) !== 0) {
                $this->priceHistory($product, 'selling', $oldSelling, $product->selling_price, 'Ubah produk');
            } elseif ($oldSelling === null) {
                $this->priceHistory($product, 'selling', null, $product->selling_price, 'Produk baru');
            }
            if ($oldPurchase !== null && bccomp((string) $oldPurchase, (string) $product->last_purchase_price, 4) !== 0) {
                $this->priceHistory($product, 'purchase', $oldPurchase, $product->last_purchase_price, 'Ubah produk (manual)');
            }

            return $product->fresh(['units.unit', 'prices', 'suppliers', 'bundleItems', 'variants']);
        });
    }

    private function syncUnits(Product $product, array $units): void
    {
        // satuan dasar selalu ada dengan konversi 1
        $rows = collect($units)->filter(fn ($u) => ! empty($u['unit_id']))->keyBy('unit_id');
        $base = $rows->get($product->base_unit_id, ['unit_id' => $product->base_unit_id]);
        $rows->put($product->base_unit_id, array_merge($base, ['conversion' => 1, 'is_base' => true, 'selling_price' => $product->selling_price]));

        $keep = [];
        $hasDefaultSale = $rows->contains(fn ($u) => ! empty($u['is_default_sale']));
        $hasDefaultPurchase = $rows->contains(fn ($u) => ! empty($u['is_default_purchase']));
        foreach ($rows as $unitId => $u) {
            $isBase = (int) $unitId === (int) $product->base_unit_id;
            $pu = ProductUnit::updateOrCreate(
                ['product_id' => $product->id, 'unit_id' => $unitId],
                [
                    'conversion' => $isBase ? 1 : $u['conversion'],
                    'barcode' => ($u['barcode'] ?? null) ?: null,
                    'selling_price' => $isBase ? $product->selling_price : ($u['selling_price'] ?? 0),
                    'is_base' => $isBase,
                    'is_default_sale' => $hasDefaultSale ? ! empty($u['is_default_sale']) : $isBase,
                    'is_default_purchase' => $hasDefaultPurchase ? ! empty($u['is_default_purchase']) : $isBase,
                ],
            );
            $keep[] = $pu->id;
        }
        $product->units()->whereNotIn('id', $keep)->delete();
    }

    private function syncPrices(Product $product, array $prices): void
    {
        $unitMap = $product->units()->pluck('id', 'unit_id');
        $product->prices()->delete();
        foreach ($prices as $p) {
            if (! isset($unitMap[$p['unit_id']]) || $p['price'] === null || $p['price'] === '') {
                continue;
            }
            $product->prices()->create([
                'product_unit_id' => $unitMap[$p['unit_id']],
                'price_level_id' => $p['price_level_id'],
                'min_qty' => $p['min_qty'] ?? 1,
                'price' => $p['price'],
                'discount' => $p['discount'] ?? 0,
            ]);
        }
    }

    private function syncSuppliers(Product $product, array $suppliers): void
    {
        $keep = [];
        foreach ($suppliers as $s) {
            $row = $product->suppliers()->updateOrCreate(['supplier_id' => $s['supplier_id']], [
                'supplier_sku' => $s['supplier_sku'] ?? null,
                'last_price' => $s['last_price'] ?? 0,
                'lead_time_days' => $s['lead_time_days'] ?? 0,
                'is_primary' => ! empty($s['is_primary']),
            ]);
            $keep[] = $row->id;
        }
        $product->suppliers()->whereNotIn('id', $keep)->delete();
    }

    private function syncBundle(Product $product, array $items): void
    {
        $product->bundleItems()->delete();
        foreach ($items as $i) {
            if ((int) $i['component_id'] === $product->id) {
                continue;
            }
            $product->bundleItems()->create(['component_id' => $i['component_id'], 'qty' => $i['qty']]);
        }
    }

    /**
     * Varian disimpan sebagai produk anak (punya SKU, barcode, harga, dan stok sendiri).
     */
    private function syncVariants(Product $product, array $variants): void
    {
        $keep = [];
        foreach ($variants as $v) {
            $child = ! empty($v['id']) ? $product->variants()->find($v['id']) : null;
            $child ??= new Product(['parent_id' => $product->id]);
            $child->fill([
                'sku' => $v['sku'],
                'name' => $product->name.' - '.$v['variant_name'],
                'variant_name' => $v['variant_name'],
                'type' => 'goods',
                'category_id' => $product->category_id,
                'brand_id' => $product->brand_id,
                'base_unit_id' => $product->base_unit_id,
                'selling_price' => $v['selling_price'] ?? $product->selling_price,
                'last_purchase_price' => $v['purchase_price'] ?? $product->last_purchase_price,
                'min_stock' => $product->min_stock,
                'track_stock' => $product->track_stock,
                'is_purchasable' => $product->is_purchasable,
                'is_sellable' => $product->is_sellable,
                'show_in_pos' => $product->show_in_pos,
                'sales_tax_rate' => $product->sales_tax_rate,
                'purchase_tax_rate' => $product->purchase_tax_rate,
                'is_active' => $product->is_active && ($v['is_active'] ?? true),
            ]);
            $child->parent_id = $product->id;
            $child->save();
            ProductUnit::updateOrCreate(
                ['product_id' => $child->id, 'unit_id' => $product->base_unit_id],
                ['conversion' => 1, 'barcode' => ($v['barcode'] ?? null) ?: null, 'selling_price' => $child->selling_price, 'is_base' => true, 'is_default_sale' => true, 'is_default_purchase' => true],
            );
            $keep[] = $child->id;
        }
        // varian yang dihapus dari form dinonaktifkan (bukan dihapus) agar histori stok tetap utuh
        $product->variants()->whereNotIn('id', $keep)->update(['is_active' => false]);
    }

    private function storeImage(Product $product, UploadedFile $image): void
    {
        $path = $image->storeAs('products/'.$product->business_id, Str::uuid().'.'.$image->extension(), 'public');
        if ($product->image_path) {
            Storage::disk('public')->delete($product->image_path);
        }
        $product->forceFill(['image_path' => $path])->saveQuietly();
    }

    /**
     * Ubah banyak produk sekaligus. Harga: set nilai baru, naik/turun persen, atau tambah/kurang rupiah,
     * dengan pembulatan ke atas opsional (100/500/1.000). Riwayat harga & audit tetap dicatat per produk.
     */
    public function bulk(Builder $query, array $data): int
    {
        return DB::transaction(function () use ($query, $data) {
            $count = 0;
            $query->with('variants:id,parent_id')->orderBy('id')->chunkById(200, function ($products) use ($data, &$count) {
                foreach ($products as $p) {
                    $ids = array_merge([$p->id], $p->variants->pluck('id')->all()); // varian ikut induknya (kecuali harga)
                    $changes = match ($data['action']) {
                        'category' => ['category_id' => $data['category_id']],
                        'brand' => ['brand_id' => $data['brand_id'] ?? null],
                        'activate' => ['is_active' => true],
                        'deactivate' => ['is_active' => false],
                        'pos_show' => ['show_in_pos' => true],
                        'pos_hide' => ['show_in_pos' => false],
                        default => null,
                    };
                    if ($changes !== null) {
                        $old = $p->only(array_keys($changes));
                        Product::whereIn('id', $ids)->update($changes + ['updated_at' => now()]);
                        AuditLogger::log('updated', $p, 'Ubah massal produk', $old, $changes);
                        $count++;

                        continue;
                    }
                    $old = (string) $p->selling_price;
                    $value = (string) $data['price_value'];
                    $new = match ($data['price_mode']) {
                        'set' => $value,
                        'percent' => bcmul($old, bcadd('1', bcdiv($value, '100', 6), 6), 2),
                        default => bcadd($old, $value, 2),
                    };
                    $round = (int) ($data['rounding'] ?? 0);
                    if ($round > 0) {
                        $new = (string) (ceil((float) $new / $round) * $round);
                    }
                    if (bccomp($new, '0', 2) < 0) {
                        $new = '0';
                    }
                    if (bccomp($new, $old, 2) === 0) {
                        continue;
                    }
                    $p->forceFill(['selling_price' => $new])->saveQuietly();
                    $this->priceHistory($p, 'selling', $old, $new, 'Ubah harga massal');
                    $count++;
                }
            });

            return $count;
        });
    }

    private function priceHistory(Product $product, string $type, mixed $old, mixed $new, string $source): void
    {
        ProductPriceHistory::create([
            'product_id' => $product->id, 'type' => $type, 'old_price' => $old, 'new_price' => $new,
            'source' => $source, 'changed_by' => Auth::id(),
        ]);
        if ($old !== null) {
            AuditLogger::log('price_changed', $product, ($type === 'selling' ? 'Harga jual' : 'Harga beli').' diubah', ['price' => $old], ['price' => $new]);
        }
    }
}
