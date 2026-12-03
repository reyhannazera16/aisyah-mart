<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use App\Domain\Support\TracksUser;
use Illuminate\Database\Eloquent\Model;

/** Satu dokumen penerimaan piutang / pembayaran hutang untuk banyak faktur sekaligus (seperti Beecloud). */
class PaymentBatch extends Model
{
    use Auditable, BelongsToBusiness, TracksUser;

    public const TYPES = ['receivable' => 'Penerimaan piutang', 'payable' => 'Pembayaran hutang'];

    protected $guarded = ['id', 'business_id'];

    protected $casts = ['date' => 'date', 'total' => 'decimal:2'];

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

    public function method()
    {
        return $this->belongsTo(PaymentMethod::class, 'payment_method_id');
    }

    public function salePayments()
    {
        return $this->hasMany(SalePayment::class);
    }

    public function supplierPayments()
    {
        return $this->hasMany(SupplierPayment::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function partyName(): string
    {
        return $this->type === 'receivable' ? ($this->customer?->name ?? 'Pelanggan umum') : ($this->supplier?->name ?? '-');
    }
}
