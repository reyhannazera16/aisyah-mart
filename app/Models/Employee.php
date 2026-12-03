<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Employee extends Model
{
    use Auditable, BelongsToBusiness, SoftDeletes;

    protected $guarded = ['id', 'business_id'];

    protected $casts = ['is_active' => 'boolean', 'is_salesman' => 'boolean'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
