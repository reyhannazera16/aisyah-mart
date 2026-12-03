<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductBundleItem extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['qty' => 'decimal:4'];

    public function component()
    {
        return $this->belongsTo(Product::class, 'component_id');
    }
}
