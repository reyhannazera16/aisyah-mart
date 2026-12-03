<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockTransferItem extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['qty_requested' => 'decimal:4', 'qty_sent' => 'decimal:4', 'qty_received' => 'decimal:4'];

    public function product()
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }
}
