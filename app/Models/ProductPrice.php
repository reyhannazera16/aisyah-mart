<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductPrice extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['min_qty' => 'decimal:4', 'price' => 'decimal:2', 'discount' => 'decimal:2'];

    public function priceLevel()
    {
        return $this->belongsTo(PriceLevel::class);
    }

    public function productUnit()
    {
        return $this->belongsTo(ProductUnit::class);
    }
}
