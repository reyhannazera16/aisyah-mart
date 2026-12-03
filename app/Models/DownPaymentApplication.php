<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Pemakaian uang muka pada faktur penjualan / pembelian. */
class DownPaymentApplication extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['date' => 'date', 'amount' => 'decimal:2'];

    public function downPayment()
    {
        return $this->belongsTo(DownPayment::class);
    }

    public function applicable()
    {
        return $this->morphTo();
    }
}
