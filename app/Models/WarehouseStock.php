<?php

namespace App\Models;

use App\Domain\Support\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

/** Cache stok per gudang — hanya diubah oleh InventoryLedger. */
class WarehouseStock extends Model
{
    use BelongsToBusiness;

    protected $guarded = ['id', 'business_id', 'qty'];

    protected $casts = ['qty' => 'decimal:4', 'min_stock' => 'decimal:4', 'last_movement_at' => 'datetime'];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }
}
