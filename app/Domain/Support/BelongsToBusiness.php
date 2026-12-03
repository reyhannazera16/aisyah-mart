<?php

namespace App\Domain\Support;

use App\Models\Business;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Membatasi seluruh query model ke bisnis milik user yang login (mencegah IDOR/BOLA lintas bisnis)
 * dan mengisi business_id otomatis saat create.
 */
trait BelongsToBusiness
{
    public static function bootBelongsToBusiness(): void
    {
        static::addGlobalScope('business', function (Builder $q) {
            $businessId = CurrentBusiness::id();
            if ($businessId !== null) {
                $q->where($q->getModel()->getTable().'.business_id', $businessId);
            }
        });

        static::creating(function ($model) {
            if (empty($model->business_id)) {
                $model->business_id = CurrentBusiness::id();
            }
        });
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}
