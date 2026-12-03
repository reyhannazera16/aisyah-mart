<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

/** Proyek: penanda transaksi untuk menghitung laba per proyek. */
class Project extends Model
{
    use Auditable, BelongsToBusiness;

    public const STATUSES = ['active' => 'Berjalan', 'done' => 'Selesai', 'cancelled' => 'Dibatalkan'];

    protected $guarded = ['id', 'business_id'];

    protected $casts = ['start_date' => 'date', 'end_date' => 'date', 'budget' => 'decimal:2'];

    public function customer()
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }
}
