<?php

namespace App\Models;

use App\Domain\Support\BelongsToBusiness;
use App\Domain\Support\TracksUser;
use Illuminate\Database\Eloquent\Model;

/** Transaksi kasir yang ditunda (antrian), dipanggil kembali untuk dibayar. */
class PosHeldCart extends Model
{
    use BelongsToBusiness, TracksUser;

    protected $guarded = ['id', 'business_id'];

    protected $casts = ['cart' => 'array', 'total' => 'decimal:2'];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
