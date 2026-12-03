<?php

namespace App\Models;

use App\Domain\Support\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

/** Mutasi poin member (dapat, pakai, dibalik, koreksi). */
class LoyaltyPoint extends Model
{
    use BelongsToBusiness;

    public const UPDATED_AT = null;

    public const TYPES = ['earn' => 'Poin didapat', 'redeem' => 'Poin dipakai', 'reverse' => 'Pembatalan', 'adjust' => 'Koreksi'];

    protected $guarded = ['id', 'business_id'];

    protected $casts = ['created_at' => 'datetime'];

    public function sale()
    {
        return $this->belongsTo(Sale::class);
    }
}
