<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use App\Domain\Support\TracksUser;
use Illuminate\Database\Eloquent\Model;

/** Pengiriman barang (Delivery Order) dari Sales Order. */
class Delivery extends Model
{
    use Auditable, BelongsToBusiness, TracksUser;

    protected $guarded = ['id', 'business_id'];

    protected $casts = ['date' => 'datetime', 'cost_amount' => 'decimal:2', 'voided_at' => 'datetime'];

    public const STATUSES = ['posted' => 'Terkirim, belum ditagih', 'invoiced' => 'Sudah ditagih', 'void' => 'Dibatalkan'];

    public function items()
    {
        return $this->hasMany(DeliveryItem::class);
    }

    public function order()
    {
        return $this->belongsTo(SalesOrder::class, 'sales_order_id');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class)->withTrashed();
    }

    public function sale()
    {
        return $this->belongsTo(Sale::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
