<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PurchaseOrderItem extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['qty' => 'decimal:4', 'conversion' => 'decimal:4', 'unit_price' => 'decimal:4', 'discount' => 'decimal:2', 'tax_rate' => 'decimal:2', 'subtotal' => 'decimal:2', 'received_qty' => 'decimal:4'];

    public function product()
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function unit()
    {
        return $this->belongsTo(Unit::class)->withTrashed();
    }
}
