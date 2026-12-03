<?php

namespace App\Domain\Sales;

use App\Domain\Inventory\InventoryException;
use App\Domain\Support\Dec;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\ProductUnit;
use App\Models\Promotion;
use Illuminate\Support\Collection;

/**
 * Harga jual per satuan & level harga (termasuk harga grosir bertingkat) dan promo otomatis.
 * Dihitung di server — harga dari klien hanya dipakai bila user berizin mengubah harga manual.
 */
class PricingService
{
    /** Harga satuan untuk produk, satuan, level harga, dan qty (dalam satuan transaksi). */
    public function unitPrice(Product $product, int $unitId, ?int $priceLevelId, string $qty): string
    {
        $unit = $this->unitRow($product, $unitId);
        if ($priceLevelId && $unit) {
            $tier = ProductPrice::where('product_unit_id', $unit->id)->where('price_level_id', $priceLevelId)
                ->where('min_qty', '<=', $qty)->orderByDesc('min_qty')->first();
            if ($tier) {
                return Dec::sub($tier->price, $tier->discount, 2);
            }
        }
        if (! $unit || $unit->is_base || (int) $unitId === (int) $product->base_unit_id) {
            return Dec::round($product->selling_price, 2);
        }

        return Dec::isPositive($unit->selling_price) ? Dec::round($unit->selling_price, 2) : Dec::mul($product->selling_price, $unit->conversion, 2);
    }

    public function conversion(Product $product, int $unitId): string
    {
        if ((int) $unitId === (int) $product->base_unit_id) {
            return '1';
        }

        return (string) ($this->unitRow($product, $unitId)?->conversion ?? throw new InventoryException("Satuan tidak terdaftar untuk {$product->name}."));
    }

    /**
     * Promo aktif terbaik (prioritas terkecil, lalu potongan terbesar) untuk satu baris.
     *
     * @return array{0: string, 1: ?Promotion} [potongan Rp, promo]
     */
    public function promoFor(Product $product, string $baseQty, string $unitPriceBase, ?int $branchId, Collection $promotions): array
    {
        $best = ['0', null];
        foreach ($promotions as $promo) {
            if (! $this->applies($promo, $product, $branchId) || Dec::cmp($baseQty, $promo->min_qty) < 0) {
                continue;
            }
            $discount = match ($promo->type) {
                'percent' => Dec::div(Dec::mul(Dec::mul($baseQty, $unitPriceBase, 4), $promo->value, 4), 100, 2),
                'amount' => Dec::mul($baseQty, $promo->value, 2),
                'buy_x_get_y' => $this->buyXGetY($promo, $baseQty, $unitPriceBase),
                default => '0',
            };
            $gross = Dec::mul($baseQty, $unitPriceBase, 2);
            $discount = Dec::cmp($discount, $gross) > 0 ? $gross : $discount;
            if ($best[1] === null || $promo->priority < $best[1]->priority || ($promo->priority === $best[1]->priority && Dec::cmp($discount, $best[0]) > 0)) {
                if (Dec::isPositive($discount)) {
                    $best = [$discount, $promo];
                }
            }
        }

        return $best;
    }

    public function activePromotions(): Collection
    {
        return Promotion::where('is_active', true)
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()))
            ->orderBy('priority')->get();
    }

    private function buyXGetY(Promotion $promo, string $qty, string $price): string
    {
        $buy = (float) $promo->buy_qty;
        $free = (float) $promo->free_qty;
        if ($buy <= 0 || $free <= 0) {
            return '0';
        }
        $sets = (int) floor((float) $qty / ($buy + $free)); // beli X gratis Y: setiap X+Y barang, Y gratis

        return Dec::mul($sets * $free, $price, 2);
    }

    private function applies(Promotion $promo, Product $product, ?int $branchId): bool
    {
        if ($promo->branch_id && $promo->branch_id !== $branchId) {
            return false;
        }

        return match ($promo->scope) {
            'all' => true,
            'products' => in_array($product->id, array_map('intval', $promo->product_ids ?? []), true),
            'categories' => $product->category_id && in_array($product->category_id, array_map('intval', $promo->category_ids ?? []), true),
            default => false,
        };
    }

    private function unitRow(Product $product, int $unitId): ?ProductUnit
    {
        return $product->relationLoaded('units') ? $product->units->firstWhere('unit_id', $unitId) : ProductUnit::where(['product_id' => $product->id, 'unit_id' => $unitId])->first();
    }
}
