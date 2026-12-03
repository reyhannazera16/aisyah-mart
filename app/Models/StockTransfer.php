<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use App\Domain\Support\TracksUser;
use Illuminate\Database\Eloquent\Model;

class StockTransfer extends Model
{
    use Auditable, BelongsToBusiness, TracksUser;

    public const STATUSES = [
        'draft' => 'Draft', 'requested' => 'Menunggu persetujuan', 'approved' => 'Disetujui', 'in_transit' => 'Dalam pengiriman',
        'received' => 'Diterima — cek selisih', 'completed' => 'Selesai', 'rejected' => 'Ditolak', 'cancelled' => 'Dibatalkan',
    ];

    protected $guarded = ['id', 'business_id', 'status'];

    protected $casts = [
        'date' => 'datetime', 'requested_at' => 'datetime', 'approved_at' => 'datetime', 'shipped_at' => 'datetime',
        'received_at' => 'datetime', 'completed_at' => 'datetime', 'cancelled_at' => 'datetime',
    ];

    public function items()
    {
        return $this->hasMany(StockTransferItem::class);
    }

    public function fromWarehouse()
    {
        return $this->belongsTo(Warehouse::class, 'from_warehouse_id')->withTrashed();
    }

    public function toWarehouse()
    {
        return $this->belongsTo(Warehouse::class, 'to_warehouse_id')->withTrashed();
    }
}
