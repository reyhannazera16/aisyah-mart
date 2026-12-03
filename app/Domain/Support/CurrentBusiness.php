<?php

namespace App\Domain\Support;

use App\Models\Business;
use Illuminate\Support\Facades\Auth;

/**
 * Konteks bisnis aktif. Diambil dari user yang login; dapat di-override untuk seeder/job.
 */
final class CurrentBusiness
{
    private static ?int $override = null;

    public static function id(): ?int
    {
        if (self::$override !== null) {
            return self::$override;
        }

        return Auth::hasUser() ? Auth::user()->business_id : null;
    }

    public static function get(): ?Business
    {
        $id = self::id();

        return $id ? Business::find($id) : null;
    }

    /**
     * Jalankan callback dalam konteks bisnis tertentu (untuk seeder, queue job, console).
     */
    public static function runAs(int $businessId, callable $callback): mixed
    {
        $previous = self::$override;
        self::$override = $businessId;
        try {
            return $callback();
        } finally {
            self::$override = $previous;
        }
    }
}
