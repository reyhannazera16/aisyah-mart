<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use App\Domain\Support\HasProjectTags;
use App\Domain\Support\TracksUser;
use Illuminate\Database\Eloquent\Model;

class PurchaseOrder extends Model
{
    use Auditable, BelongsToBusiness, HasProjectTags, TracksUser;

    protected $guarded = ['id', 'business_id', 'status'];

    protected $casts = ['date' => 'date', 'expected_date' => 'date', 'approved_at' => 'datetime', 'subtotal' => 'decimal:2', 'tax_amount' => 'decimal:2', 'total' => 'decimal:2'];

    public function items()
    {
        return $this->hasMany(PurchaseOrderItem::class);
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class)->withTrashed();
    }

    public function receipts()
    {
        return $this->hasMany(GoodsReceipt::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
