<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SalesReturnItem extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['qty' => 'decimal:4', 'net_amount' => 'decimal:2', 'tax_amount' => 'decimal:2', 'cogs' => 'decimal:2'];

    public function product()
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function saleItem()
    {
        return $this->belongsTo(SaleItem::class);
    }
}
