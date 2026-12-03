<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockRequestItem extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = ['qty' => 'decimal:4', 'approved_qty' => 'decimal:4'];

    public function product()
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }
}
