<?php

namespace App\Models;

use App\Domain\Support\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

/**
 * Log audit bersifat append-only: tidak boleh diubah atau dihapus dari aplikasi.
 */
class AuditLog extends Model
{
    use BelongsToBusiness;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = ['old_values' => 'array', 'new_values' => 'array', 'created_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(fn () => false);
        static::deleting(fn () => false);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
