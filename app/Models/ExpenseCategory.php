<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

class ExpenseCategory extends Model
{
    use Auditable, BelongsToBusiness;

    protected $guarded = ['id', 'business_id'];

    protected $casts = ['is_active' => 'boolean'];

    public function account()
    {
        return $this->belongsTo(Account::class);
    }
}
