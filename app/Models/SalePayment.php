<?php

namespace App\Models;

use App\Domain\Support\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

class SalePayment extends Model
{
    use BelongsToBusiness;

    protected $guarded = ['id', 'business_id'];

    protected $casts = ['date' => 'datetime', 'amount' => 'decimal:2', 'is_void' => 'boolean'];

    public function sale()
    {
        return $this->belongsTo(Sale::class);
    }

    public function method()
    {
        return $this->belongsTo(PaymentMethod::class, 'payment_method_id');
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
