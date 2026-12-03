<?php

namespace App\Models;

use App\Domain\Support\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

class Receipt extends Model
{
    use BelongsToBusiness;

    protected $guarded = ['id', 'business_id'];

    public function sale()
    {
        return $this->belongsTo(Sale::class);
    }

    public function logs()
    {
        return $this->hasMany(ReceiptStatusLog::class);
    }
}
