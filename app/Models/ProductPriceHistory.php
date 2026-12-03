<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductPriceHistory extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = ['old_price' => 'decimal:4', 'new_price' => 'decimal:4', 'created_at' => 'datetime'];

    public function changedBy()
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
