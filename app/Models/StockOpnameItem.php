<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockOpnameItem extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'system_qty' => 'decimal:4', 'physical_qty' => 'decimal:4', 'difference' => 'decimal:4', 'unit_cost' => 'decimal:4', 'difference_value' => 'decimal:2',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }
}
