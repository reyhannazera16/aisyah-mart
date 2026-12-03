<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use App\Domain\Support\TracksUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Catatan: kolom current_cost hanya boleh diubah oleh HPP Engine (Phase 2) — tidak dapat diisi dari form.
 * Stok tidak disimpan di tabel ini; stok berasal dari inventory ledger (stock_movements / warehouse_stocks).
 */
class Product extends Model
{
    use Auditable, BelongsToBusiness, SoftDeletes, TracksUser;

    public const TRACKS_UPDATED_BY = true;

    public const TYPES = ['goods' => 'Barang', 'service' => 'Jasa', 'bundle' => 'Paket/Bundle', 'raw_material' => 'Bahan Baku'];

    protected $guarded = ['id', 'business_id', 'current_cost', 'stock_qty', 'stock_value', 'created_by', 'updated_by'];

    protected $casts = [
        'last_purchase_price' => 'decimal:4',
        'current_cost' => 'decimal:4',
        'stock_qty' => 'decimal:4',
        'stock_value' => 'decimal:2',
        'selling_price' => 'decimal:2',
        'min_stock' => 'decimal:4',
        'max_stock' => 'decimal:4',
        'purchase_tax_rate' => 'decimal:2',
        'sales_tax_rate' => 'decimal:2',
        'track_stock' => 'boolean',
        'is_purchasable' => 'boolean',
        'is_sellable' => 'boolean',
        'show_in_pos' => 'boolean',
        'use_serial' => 'boolean',
        'has_variants' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function category()
    {
        return $this->belongsTo(ProductCategory::class, 'category_id');
    }

    public function brand()
    {
        return $this->belongsTo(Brand::class);
    }

    public function baseUnit()
    {
        return $this->belongsTo(Unit::class, 'base_unit_id');
    }

    public function units()
    {
        return $this->hasMany(ProductUnit::class)->orderByDesc('is_base')->orderBy('conversion');
    }

    public function prices()
    {
        return $this->hasMany(ProductPrice::class);
    }

    public function variants()
    {
        return $this->hasMany(Product::class, 'parent_id');
    }

    public function parent()
    {
        return $this->belongsTo(Product::class, 'parent_id');
    }

    /** Wadah kosong yang ditukar saat produk ini dijual/dibeli (tabung gas, galon). */
    public function container()
    {
        return $this->belongsTo(Product::class, 'container_product_id');
    }

    public function bundleItems()
    {
        return $this->hasMany(ProductBundleItem::class, 'bundle_id');
    }

    /** Supplier pemilik barang titipan (konsinyasi). */
    public function consignor()
    {
        return $this->belongsTo(Supplier::class, 'consignor_id')->withTrashed();
    }

    public function suppliers()
    {
        return $this->hasMany(ProductSupplier::class);
    }

    public function priceHistories()
    {
        return $this->hasMany(ProductPriceHistory::class)->latest('created_at');
    }

    /**
     * Dasar modal untuk margin: HPP aktual bila sudah ada transaksi stok masuk,
     * jika belum (HPP = 0) pakai harga beli terakhir sebagai estimasi.
     */
    public function costBasis(): string
    {
        return bccomp((string) $this->current_cost, '0', 4) > 0 ? (string) $this->current_cost : (string) $this->last_purchase_price;
    }

    public function isCostEstimated(): bool
    {
        return bccomp((string) $this->current_cost, '0', 4) <= 0;
    }

    /** Laba kotor per unit = harga jual − dasar modal. */
    public function marginAmount(): string
    {
        return bcsub((string) $this->selling_price, $this->costBasis(), 2);
    }

    public function marginPercent(): ?float
    {
        if ((float) $this->selling_price <= 0 || (float) $this->costBasis() <= 0) {
            return null;
        }

        return round(((float) $this->selling_price - (float) $this->costBasis()) / (float) $this->selling_price * 100, 2);
    }
}
