<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use App\Domain\Support\TracksUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Warehouse extends Model
{
    use Auditable, BelongsToBusiness, SoftDeletes, TracksUser;

    protected $guarded = ['id', 'business_id'];

    protected $casts = ['is_active' => 'boolean', 'is_default' => 'boolean', 'is_transit' => 'boolean'];

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }
}
