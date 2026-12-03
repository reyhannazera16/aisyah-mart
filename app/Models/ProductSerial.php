<?php

namespace App\Models;

use App\Domain\Support\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

/** Satu unit barang bernomor seri (IMEI, nomor mesin, PID). */
class ProductSerial extends Model
{
    use BelongsToBusiness;

    public const STATUSES = ['in_stock' => 'Di gudang', 'out' => 'Sudah keluar'];

    protected $guarded = ['id', 'business_id'];

    protected $casts = ['unit_cost' => 'decimal:4', 'is_generated' => 'boolean', 'first_in_at' => 'datetime'];

    public function product()
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function movements()
    {
        return $this->hasMany(SerialMovement::class)->orderBy('id');
    }
}
