<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Log satu kali eksekusi transaksi berulang. */
class RecurringRun extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = ['scheduled_for' => 'date', 'created_at' => 'datetime'];

    public function recurring()
    {
        return $this->belongsTo(RecurringTransaction::class, 'recurring_transaction_id');
    }

    public function document()
    {
        return $this->morphTo();
    }
}
