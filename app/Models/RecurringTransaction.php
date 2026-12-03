<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use App\Domain\Support\TracksUser;
use Illuminate\Database\Eloquent\Model;

/** Template transaksi yang dibuat otomatis sesuai jadwal (sewa, gaji, cicilan, langganan). */
class RecurringTransaction extends Model
{
    use Auditable, BelongsToBusiness, TracksUser;

    public const KINDS = ['voucher' => 'Voucher kas', 'journal' => 'Jurnal umum'];

    public const FREQUENCIES = ['daily' => 'Harian', 'weekly' => 'Mingguan', 'monthly' => 'Bulanan', 'yearly' => 'Tahunan'];

    protected $guarded = ['id', 'business_id', 'run_count', 'last_error'];

    protected $casts = ['template' => 'array', 'start_date' => 'date', 'next_run' => 'date', 'end_date' => 'date', 'is_active' => 'boolean'];

    public function runs()
    {
        return $this->hasMany(RecurringRun::class)->latest('id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
