<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Riwayat keluar-masuk satu nomor seri (terhubung ke stock_movements). */
class SerialMovement extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = ['date' => 'datetime', 'created_at' => 'datetime'];

    public function serial()
    {
        return $this->belongsTo(ProductSerial::class, 'product_serial_id');
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function reference()
    {
        return $this->morphTo();
    }
}
