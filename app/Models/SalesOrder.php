<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use App\Domain\Support\HasProjectTags;
use App\Domain\Support\TracksUser;
use Illuminate\Database\Eloquent\Model;

/** Penawaran (kind=quotation) atau Sales Order (kind=order). */
class SalesOrder extends Model
{
    use Auditable, BelongsToBusiness, HasProjectTags, TracksUser;

    protected $guarded = ['id', 'business_id'];

    protected $casts = ['date' => 'date', 'valid_until' => 'date', 'expected_date' => 'date', 'subtotal' => 'decimal:2', 'discount_amount' => 'decimal:2', 'tax_amount' => 'decimal:2', 'total' => 'decimal:2'];

    public const QUOTATION_STATUSES = ['draft' => 'Draft', 'sent' => 'Terkirim', 'accepted' => 'Diterima (jadi SO)', 'rejected' => 'Ditolak'];

    public const ORDER_STATUSES = ['pending' => 'Menunggu persetujuan', 'open' => 'Belum dikirim', 'partial' => 'Dikirim sebagian', 'delivered' => 'Terkirim semua', 'closed' => 'Ditutup', 'cancelled' => 'Dibatalkan'];

    public function statusLabel(): string
    {
        return ($this->kind === 'quotation' ? self::QUOTATION_STATUSES : self::ORDER_STATUSES)[$this->status] ?? $this->status;
    }

    public function items()
    {
        return $this->hasMany(SalesOrderItem::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class)->withTrashed();
    }

    public function salesman()
    {
        return $this->belongsTo(Employee::class, 'salesman_id');
    }

    public function quotation()
    {
        return $this->belongsTo(SalesOrder::class, 'quotation_id');
    }

    public function orders()
    {
        return $this->hasMany(SalesOrder::class, 'quotation_id');
    }

    public function deliveries()
    {
        return $this->hasMany(Delivery::class);
    }

    public function sales()
    {
        return $this->hasMany(Sale::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
