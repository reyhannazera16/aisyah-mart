<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use App\Domain\Support\TracksUser;
use Illuminate\Database\Eloquent\Model;

/** Cek/giro mundur: diterima dari pelanggan (in) atau diberikan ke supplier (out). */
class Giro extends Model
{
    use Auditable, BelongsToBusiness, TracksUser;

    public const STATUSES = ['pending' => 'Belum cair', 'cleared' => 'Cair', 'bounced' => 'Ditolak bank', 'void' => 'Dibatalkan'];

    public const INSTRUMENTS = ['giro' => 'Bilyet giro', 'cek' => 'Cek'];

    protected $guarded = ['id', 'business_id', 'status'];

    protected $casts = ['date' => 'date', 'due_date' => 'date', 'settled_date' => 'date', 'amount' => 'decimal:2'];

    public function partyName(): ?string
    {
        return $this->direction === 'in' ? $this->customer?->name : $this->supplier?->name;
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    public function invoice()
    {
        return $this->morphTo();
    }

    public function cashAccount()
    {
        return $this->belongsTo(CashAccount::class)->withTrashed();
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
