<?php

namespace App\Domain\Audit;

use App\Domain\Support\CurrentBusiness;
use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Request;

class AuditLogger
{
    /** Kolom yang tidak boleh masuk ke log. */
    private const HIDDEN = ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'];

    /** Saat true, log per baris dilewati (impor massal mencatat satu ringkasan sendiri). */
    public static bool $muted = false;

    public static function muted(callable $fn): mixed
    {
        $prev = self::$muted;
        self::$muted = true;
        try {
            return $fn();
        } finally {
            self::$muted = $prev;
        }
    }

    public static function log(
        string $event,
        ?Model $subject = null,
        ?string $description = null,
        ?array $old = null,
        ?array $new = null,
        ?string $reason = null,
        ?int $userId = null,
        ?int $businessId = null,
    ): ?AuditLog {
        if (self::$muted) {
            return null;
        }

        return AuditLog::create([
            'business_id' => $businessId ?? CurrentBusiness::id() ?? ($subject->business_id ?? null),
            'user_id' => $userId ?? Auth::id(),
            'event' => $event,
            'auditable_type' => $subject ? $subject->getMorphClass() : null,
            'auditable_id' => $subject?->getKey(),
            'description' => $description,
            'old_values' => $old ? self::clean($old) : null,
            'new_values' => $new ? self::clean($new) : null,
            'reason' => $reason,
            'ip_address' => Request::ip(),
            'user_agent' => substr((string) Request::userAgent(), 0, 500),
        ]);
    }

    private static function clean(array $values): array
    {
        return array_diff_key($values, array_flip(self::HIDDEN));
    }
}
