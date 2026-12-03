<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PurchaseInvoiceItem extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['qty' => 'decimal:4', 'unit_price' => 'decimal:4', 'discount' => 'decimal:2', 'tax_amount' => 'decimal:2', 'subtotal' => 'decimal:2'];

    public function product()
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }
}
