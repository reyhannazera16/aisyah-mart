<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ConsignmentItem extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['qty' => 'decimal:4', 'unit_cost' => 'decimal:4', 'total' => 'decimal:2'];

    public function consignment()
    {
        return $this->belongsTo(Consignment::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }
}
