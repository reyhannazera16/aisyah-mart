<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use App\Domain\Support\TracksUser;
use Illuminate\Database\Eloquent\Model;

/** Rekonsiliasi saldo buku vs rekening koran untuk satu akun bank pada satu tanggal. */
class BankReconciliation extends Model
{
    use Auditable, BelongsToBusiness, TracksUser;

    public const STATUSES = ['draft' => 'Draft', 'completed' => 'Selesai'];

    protected $guarded = ['id', 'business_id', 'status', 'completed_by', 'completed_at'];

    protected $casts = ['statement_date' => 'date', 'statement_balance' => 'decimal:2', 'opening_balance' => 'decimal:2', 'cleared_balance' => 'decimal:2', 'completed_at' => 'datetime'];

    public function cashAccount()
    {
        return $this->belongsTo(CashAccount::class)->withTrashed();
    }

    public function transactions()
    {
        return $this->hasMany(CashTransaction::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function completer()
    {
        return $this->belongsTo(User::class, 'completed_by');
    }
}
