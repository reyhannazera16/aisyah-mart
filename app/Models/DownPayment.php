<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use App\Domain\Support\Dec;
use App\Domain\Support\TracksUser;
use Illuminate\Database\Eloquent\Model;

/** Uang muka pelanggan (diterima) atau supplier (dibayar). */
class DownPayment extends Model
{
    use Auditable, BelongsToBusiness, TracksUser;

    protected $guarded = ['id', 'business_id'];

    protected $casts = ['date' => 'date', 'amount' => 'decimal:2', 'applied_amount' => 'decimal:2', 'voided_at' => 'datetime'];

    public const STATUSES = ['open' => 'Tersedia', 'used' => 'Terpakai habis', 'void' => 'Dibatalkan'];

    public function remaining(): string
    {
        return Dec::sub($this->amount, $this->applied_amount, 2);
    }

    public function partyName(): ?string
    {
        return $this->party_type === 'customer' ? $this->customer?->name : $this->supplier?->name;
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    public function cashAccount()
    {
        return $this->belongsTo(CashAccount::class)->withTrashed();
    }

    public function applications()
    {
        return $this->hasMany(DownPaymentApplication::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
