<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use App\Domain\Support\TracksUser;
use Illuminate\Database\Eloquent\Model;

/** Produksi: bahan keluar dari stok, barang jadi masuk dengan HPP = bahan + overhead. */
class Production extends Model
{
    use Auditable, BelongsToBusiness, TracksUser;

    protected $guarded = ['id', 'business_id'];

    protected $casts = ['date' => 'datetime', 'batches' => 'decimal:4', 'output_qty' => 'decimal:4', 'material_cost' => 'decimal:2', 'overhead_cost' => 'decimal:2', 'total_cost' => 'decimal:2', 'unit_cost' => 'decimal:4', 'voided_at' => 'datetime'];

    public const STATUSES = ['draft' => 'Draft', 'posted' => 'Selesai', 'void' => 'Dibatalkan'];

    public function items()
    {
        return $this->hasMany(ProductionItem::class);
    }

    public function bom()
    {
        return $this->belongsTo(Bom::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class)->withTrashed();
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
