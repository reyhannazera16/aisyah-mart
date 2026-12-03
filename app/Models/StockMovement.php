<?php

namespace App\Models;

use App\Domain\Support\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

/**
 * Inventory ledger (append-only). Tidak boleh dihapus; koreksi memakai movement pembalik.
 */
class StockMovement extends Model
{
    use BelongsToBusiness;

    public const UPDATED_AT = null;

    public const TYPES = [
        'opening' => 'Stok awal', 'purchase' => 'Pembelian', 'customer_return' => 'Retur pelanggan', 'production' => 'Hasil produksi',
        'adjustment_in' => 'Penyesuaian (+)', 'opname_in' => 'Stock opname (+)', 'transfer_in' => 'Transfer masuk',
        'sale' => 'Penjualan', 'internal_use' => 'Pemakaian internal', 'damaged' => 'Barang rusak', 'lost' => 'Barang hilang',
        'supplier_return' => 'Retur ke supplier', 'adjustment_out' => 'Penyesuaian (−)', 'opname_out' => 'Stock opname (−)',
        'transfer_out' => 'Transfer keluar', 'transfer_loss' => 'Selisih transfer', 'reversal' => 'Pembatalan',
        'delivery' => 'Pengiriman (DO)', 'production_use' => 'Bahan produksi', 'consignment_in' => 'Terima titipan', 'consignment_out' => 'Retur titipan',
        'container_in' => 'Wadah kosong dari pembeli (tukar)', 'container_out' => 'Wadah kosong ditukar ke supplier',
    ];

    protected $guarded = ['id'];

    protected $casts = [
        'date' => 'datetime', 'created_at' => 'datetime', 'qty' => 'decimal:4', 'unit_cost' => 'decimal:4', 'total_cost' => 'decimal:2',
        'warehouse_qty_before' => 'decimal:4', 'warehouse_qty_after' => 'decimal:4', 'product_qty_after' => 'decimal:4',
        'product_value_after' => 'decimal:2', 'avg_cost_after' => 'decimal:4', 'affects_cost' => 'boolean', 'is_reversed' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::deleting(fn () => false);
    }

    public function product()
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class)->withTrashed();
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reference()
    {
        return $this->morphTo();
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }
}
