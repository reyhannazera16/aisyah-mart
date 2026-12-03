<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use App\Domain\Support\TracksUser;
use Illuminate\Database\Eloquent\Model;

/**
 * Nota potong: mengurangi sisa tagihan tanpa barang kembali.
 * Pelanggan = nota kredit (potongan harga/klaim), supplier = nota debit (potongan dari supplier).
 */
class AdjustmentNote extends Model
{
    use Auditable, BelongsToBusiness, TracksUser;

    public const TYPES = ['customer' => 'Nota kredit pelanggan', 'supplier' => 'Nota debit supplier'];

    protected $guarded = ['id', 'business_id', 'status'];

    protected $casts = ['date' => 'date', 'amount' => 'decimal:2', 'voided_at' => 'datetime'];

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

    public function invoice()
    {
        return $this->morphTo();
    }

    public function account()
    {
        return $this->belongsTo(Account::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
