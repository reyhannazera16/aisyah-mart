<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

/** Departemen / divisi: penanda transaksi untuk laba & biaya per departemen. */
class Department extends Model
{
    use Auditable, BelongsToBusiness;

    protected $guarded = ['id', 'business_id'];

    protected $casts = ['is_active' => 'boolean'];
}
