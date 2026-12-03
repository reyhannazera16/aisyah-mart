<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockDocumentItem extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'qty' => 'decimal:4', 'conversion' => 'decimal:4', 'base_qty' => 'decimal:4', 'unit_price' => 'decimal:4', 'discount' => 'decimal:2',
        'extra_cost' => 'decimal:2', 'unit_cost' => 'decimal:4', 'total_cost' => 'decimal:2', 'serials' => 'array',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function unit()
    {
        return $this->belongsTo(Unit::class)->withTrashed();
    }
}
