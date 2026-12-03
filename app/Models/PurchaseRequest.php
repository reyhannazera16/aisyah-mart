<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use App\Domain\Support\TracksUser;
use Illuminate\Database\Eloquent\Model;

/** Permintaan pembelian (internal) sebelum dibuat PO. */
class PurchaseRequest extends Model
{
    use Auditable, BelongsToBusiness, TracksUser;

    protected $guarded = ['id', 'business_id'];

    protected $casts = ['date' => 'date', 'needed_date' => 'date', 'approved_at' => 'datetime'];

    public const STATUSES = ['draft' => 'Draft', 'submitted' => 'Menunggu persetujuan', 'approved' => 'Disetujui', 'partial' => 'Sebagian jadi PO', 'ordered' => 'Sudah jadi PO', 'rejected' => 'Ditolak', 'cancelled' => 'Dibatalkan'];

    public function items()
    {
        return $this->hasMany(PurchaseRequestItem::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class)->withTrashed();
    }

    public function orders()
    {
        return $this->hasMany(PurchaseOrder::class);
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
