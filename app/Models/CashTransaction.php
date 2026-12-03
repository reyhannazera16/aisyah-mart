<?php

namespace App\Models;

use App\Domain\Support\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

class CashTransaction extends Model
{
    use BelongsToBusiness;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = ['date' => 'datetime', 'created_at' => 'datetime', 'amount' => 'decimal:2', 'balance_after' => 'decimal:2', 'is_reversed' => 'boolean'];

    public function account()
    {
        return $this->belongsTo(CashAccount::class, 'cash_account_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reference()
    {
        return $this->morphTo();
    }
}
