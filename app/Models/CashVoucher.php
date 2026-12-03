<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use App\Domain\Support\HasProjectTags;
use App\Domain\Support\TracksUser;
use Illuminate\Database\Eloquent\Model;

/** Voucher kas: biaya, pendapatan lain, transfer antar kas, saldo awal kas. */
class CashVoucher extends Model
{
    use Auditable, BelongsToBusiness, HasProjectTags, TracksUser;

    public const TYPES = ['expense' => 'Biaya', 'income' => 'Pendapatan lain', 'transfer' => 'Transfer kas', 'opening' => 'Saldo awal kas'];

    public const STATUSES = ['pending' => 'Menunggu persetujuan', 'posted' => 'Diposting', 'rejected' => 'Ditolak', 'void' => 'Dibatalkan'];

    protected $guarded = ['id', 'business_id', 'status', 'approved_by', 'approved_at', 'voided_by', 'voided_at'];

    protected $casts = ['date' => 'date', 'amount' => 'decimal:2', 'approved_at' => 'datetime', 'voided_at' => 'datetime'];

    public function cashAccount()
    {
        return $this->belongsTo(CashAccount::class)->withTrashed();
    }

    public function toCashAccount()
    {
        return $this->belongsTo(CashAccount::class, 'to_cash_account_id')->withTrashed();
    }

    public function category()
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id');
    }

    public function account()
    {
        return $this->belongsTo(Account::class);
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function attachments()
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }
}
