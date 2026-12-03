<?php

namespace App\Models;

use App\Domain\Support\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

class ProductCostHistory extends Model
{
    use BelongsToBusiness;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = [
        'qty_before' => 'decimal:4', 'cost_before' => 'decimal:4', 'qty_after' => 'decimal:4', 'cost_after' => 'decimal:4',
        'value_after' => 'decimal:2', 'created_at' => 'datetime',
    ];

    public function movement()
    {
        return $this->belongsTo(StockMovement::class, 'stock_movement_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }
}
