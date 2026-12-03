<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use App\Domain\Support\TracksUser;
use Illuminate\Database\Eloquent\Model;

class Promotion extends Model
{
    use Auditable, BelongsToBusiness, TracksUser;

    protected $guarded = ['id', 'business_id'];

    protected $casts = ['value' => 'decimal:2', 'buy_qty' => 'decimal:4', 'free_qty' => 'decimal:4', 'min_qty' => 'decimal:4', 'product_ids' => 'array', 'category_ids' => 'array', 'starts_at' => 'datetime', 'ends_at' => 'datetime', 'is_active' => 'boolean'];
}
