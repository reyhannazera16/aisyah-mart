<?php

namespace App\Domain\Support;

use Illuminate\Support\Facades\Auth;

/**
 * Mengisi created_by / updated_by otomatis. Model wajib mendefinisikan konstanta TRACKS_UPDATED_BY bila punya kolom updated_by.
 */
trait TracksUser
{
    public static function bootTracksUser(): void
    {
        static::creating(function ($model) {
            if (Auth::hasUser() && empty($model->created_by)) {
                $model->created_by = Auth::id();
            }
        });

        static::updating(function ($model) {
            if (Auth::hasUser() && defined(static::class.'::TRACKS_UPDATED_BY')) {
                $model->updated_by = Auth::id();
            }
        });
    }
}
