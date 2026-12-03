<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SaleItem extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['qty' => 'decimal:4', 'conversion' => 'decimal:4', 'base_qty' => 'decimal:4', 'unit_price' => 'decimal:2', 'discount' => 'decimal:2', 'promo_discount' => 'decimal:2', 'subtotal' => 'decimal:2', 'tax_rate' => 'decimal:2', 'tax_amount' => 'decimal:2', 'net_amount' => 'decimal:2', 'cogs' => 'decimal:2', 'returned_qty' => 'decimal:4'];

    public function sale()
    {
        return $this->belongsTo(Sale::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function unit()
    {
        return $this->belongsTo(Unit::class)->withTrashed();
    }

    public function promotion()
    {
        return $this->belongsTo(Promotion::class);
    }
}
