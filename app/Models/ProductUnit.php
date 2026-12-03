<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductUnit extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'conversion' => 'decimal:4',
        'selling_price' => 'decimal:2',
        'is_base' => 'boolean',
        'is_default_purchase' => 'boolean',
        'is_default_sale' => 'boolean',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function unit()
    {
        return $this->belongsTo(Unit::class);
    }
}
