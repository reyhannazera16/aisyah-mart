<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

/** Terminal kasir: meja/perangkat kasir di suatu cabang, dengan gudang & laci kas bawaannya. */
class PosTerminal extends Model
{
    use Auditable, BelongsToBusiness;

    protected $guarded = ['id', 'business_id'];

    protected $casts = ['is_active' => 'boolean', 'last_download_at' => 'datetime', 'last_upload_at' => 'datetime'];

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function cashAccount()
    {
        return $this->belongsTo(CashAccount::class)->withTrashed();
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }
}
