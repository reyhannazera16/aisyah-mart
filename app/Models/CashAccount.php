<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class CashAccount extends Model
{
    use Auditable, BelongsToBusiness, SoftDeletes;

    protected $guarded = ['id', 'business_id', 'balance'];

    protected $casts = ['balance' => 'decimal:2', 'is_active' => 'boolean'];
}
