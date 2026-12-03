<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use App\Domain\Support\TracksUser;
use Illuminate\Database\Eloquent\Model;

class StockOpname extends Model
{
    use Auditable, BelongsToBusiness, TracksUser;

    public const STATUSES = ['draft' => 'Penghitungan', 'submitted' => 'Menunggu persetujuan', 'approved' => 'Disetujui & diposting', 'rejected' => 'Ditolak'];

    protected $guarded = ['id', 'business_id', 'status'];

    protected $casts = ['date' => 'datetime', 'submitted_at' => 'datetime', 'approved_at' => 'datetime', 'total_difference_value' => 'decimal:2'];

    public function items()
    {
        return $this->hasMany(StockOpnameItem::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class)->withTrashed();
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function submitter()
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
