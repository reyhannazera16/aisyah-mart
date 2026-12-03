<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use App\Domain\Support\TracksUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Customer extends Model
{
    use Auditable, BelongsToBusiness, SoftDeletes, TracksUser;

    protected $guarded = ['id', 'business_id'];

    protected $casts = ['is_active' => 'boolean', 'is_taxable' => 'boolean', 'price_includes_tax' => 'boolean', 'credit_limit' => 'decimal:2', 'points' => 'integer'];

    public function priceLevel()
    {
        return $this->belongsTo(PriceLevel::class);
    }

    public function salesman()
    {
        return $this->belongsTo(Employee::class, 'salesman_id');
    }
}
