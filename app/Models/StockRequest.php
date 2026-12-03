<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use App\Domain\Support\TracksUser;
use Illuminate\Database\Eloquent\Model;

/** Permintaan barang dari gudang/cabang ke gudang lain; disetujui → menjadi transfer stok. */
class StockRequest extends Model
{
    use Auditable, BelongsToBusiness, TracksUser;

    public const STATUSES = ['draft' => 'Draft', 'submitted' => 'Diajukan', 'approved' => 'Disetujui', 'rejected' => 'Ditolak', 'fulfilled' => 'Dibuat transfer', 'cancelled' => 'Dibatalkan'];

    protected $guarded = ['id', 'business_id', 'status', 'approved_by', 'approved_at', 'stock_transfer_id'];

    protected $casts = ['date' => 'date', 'needed_date' => 'date', 'approved_at' => 'datetime'];

    public function items()
    {
        return $this->hasMany(StockRequestItem::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function sourceWarehouse()
    {
        return $this->belongsTo(Warehouse::class, 'source_warehouse_id');
    }

    public function transfer()
    {
        return $this->belongsTo(StockTransfer::class, 'stock_transfer_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
