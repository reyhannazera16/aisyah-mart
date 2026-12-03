<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Log backup database (sistem, bukan per bisnis). */
class Backup extends Model
{
    protected $fillable = ['filename', 'disk', 'size', 'checksum', 'status', 'trigger', 'tables', 'rows', 'manifest', 'duration_ms', 'error',
        'verify_status', 'verify_message', 'verified_at', 'created_by'];

    protected function casts(): array
    {
        return ['manifest' => 'array', 'verified_at' => 'datetime', 'size' => 'integer', 'rows' => 'integer', 'tables' => 'integer'];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
