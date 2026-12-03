<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use App\Domain\Support\TracksUser;
use Illuminate\Database\Eloquent\Model;

class SupplierPayment extends Model
{
    use Auditable, BelongsToBusiness, TracksUser;

    protected $guarded = ['id', 'business_id'];

    protected $casts = ['date' => 'date', 'amount' => 'decimal:2', 'is_void' => 'boolean'];

    public function invoice()
    {
        return $this->belongsTo(PurchaseInvoice::class, 'purchase_invoice_id');
    }

    public function cashAccount()
    {
        return $this->belongsTo(CashAccount::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
