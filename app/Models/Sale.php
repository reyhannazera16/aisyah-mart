<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use App\Domain\Support\HasProjectTags;
use App\Domain\Support\TracksUser;
use Illuminate\Database\Eloquent\Model;

class Sale extends Model
{
    use Auditable, BelongsToBusiness, HasProjectTags, TracksUser;

    protected $guarded = ['id', 'business_id'];

    protected $casts = ['date' => 'datetime', 'due_date' => 'date', 'voided_at' => 'datetime', 'price_includes_tax' => 'boolean', 'gross_amount' => 'decimal:2', 'line_discount' => 'decimal:2', 'discount_amount' => 'decimal:2', 'net_amount' => 'decimal:2', 'tax_amount' => 'decimal:2', 'rounding' => 'decimal:2', 'total' => 'decimal:2', 'paid_amount' => 'decimal:2', 'change_amount' => 'decimal:2', 'balance_due' => 'decimal:2', 'adjusted_amount' => 'decimal:2', 'returned_amount' => 'decimal:2', 'cogs_amount' => 'decimal:2', 'gross_profit' => 'decimal:2', 'points_earned' => 'integer', 'points_redeemed' => 'integer', 'points_value' => 'decimal:2', 'offline_at' => 'datetime'];

    public function items()
    {
        return $this->hasMany(SaleItem::class);
    }

    public function payments()
    {
        return $this->hasMany(SalePayment::class);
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
        return $this->belongsTo(Employee::class, 'salesman_id')->withTrashed();
    }

    public function channel()
    {
        return $this->belongsTo(Channel::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function voider()
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function receipt()
    {
        return $this->hasOne(Receipt::class);
    }

    public function returns()
    {
        return $this->hasMany(SalesReturn::class);
    }

    public function posSession()
    {
        return $this->belongsTo(PosSession::class);
    }
}
