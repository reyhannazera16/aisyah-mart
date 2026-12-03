<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Lapisan biaya FIFO: setiap barang masuk membentuk satu layer. */
class InventoryCostLayer extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['date' => 'datetime', 'qty_in' => 'decimal:4', 'qty_remaining' => 'decimal:4', 'unit_cost' => 'decimal:4'];
}
