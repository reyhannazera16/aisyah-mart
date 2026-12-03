<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use App\Domain\Support\TracksUser;
use Illuminate\Database\Eloquent\Model;

/** Dokumen barang masuk / keluar manual. */
class StockDocument extends Model
{
    use Auditable, BelongsToBusiness, TracksUser;

    public const IN_SOURCES = [
        'opening' => 'Stok awal', 'purchase' => 'Pembelian dari supplier', 'customer_return' => 'Retur pelanggan',
        'production' => 'Hasil produksi', 'adjustment' => 'Penyesuaian stok (+)',
    ];

    public const OUT_SOURCES = [
        'internal_use' => 'Pemakaian internal', 'damaged' => 'Barang rusak', 'lost' => 'Barang hilang',
        'supplier_return' => 'Retur ke supplier', 'adjustment' => 'Penyesuaian stok (−)',
    ];

    public const STATUSES = ['draft' => 'Draft', 'posted' => 'Diposting', 'void' => 'Dibatalkan'];

    protected $guarded = ['id', 'business_id', 'status', 'posted_by', 'posted_at', 'voided_by', 'voided_at', 'void_reason'];

    protected $casts = ['date' => 'datetime', 'posted_at' => 'datetime', 'voided_at' => 'datetime', 'extra_cost' => 'decimal:2', 'total' => 'decimal:2'];

    public function items()
    {
        return $this->hasMany(StockDocumentItem::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class)->withTrashed();
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function poster()
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    public function voider()
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function attachments()
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    public function movementType(): string
    {
        return $this->source === 'adjustment' ? ($this->direction === 'in' ? 'adjustment_in' : 'adjustment_out') : $this->source;
    }

    public function sourceLabel(): string
    {
        return ($this->direction === 'in' ? self::IN_SOURCES : self::OUT_SOURCES)[$this->source] ?? $this->source;
    }
}
