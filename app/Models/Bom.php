<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

/** Resep produksi (Bill of Materials): bahan per resep untuk menghasilkan barang jadi. */
class Bom extends Model
{
    use Auditable, BelongsToBusiness;

    protected $guarded = ['id', 'business_id'];

    protected $casts = ['output_qty' => 'decimal:4', 'overhead_cost' => 'decimal:2', 'is_active' => 'boolean'];

    public function items()
    {
        return $this->hasMany(BomItem::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function productions()
    {
        return $this->hasMany(Production::class);
    }
}
