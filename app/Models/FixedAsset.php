<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use App\Domain\Support\Dec;
use App\Domain\Support\TracksUser;
use Illuminate\Database\Eloquent\Model;

/** Aset tetap dengan penyusutan garis lurus bulanan. */
class FixedAsset extends Model
{
    use Auditable, BelongsToBusiness, TracksUser;

    protected $guarded = ['id', 'business_id'];

    protected $casts = ['acquisition_date' => 'date', 'depreciation_start' => 'date', 'disposed_at' => 'date', 'cost' => 'decimal:2', 'residual_value' => 'decimal:2', 'accumulated_depreciation' => 'decimal:2', 'disposal_proceeds' => 'decimal:2'];

    public const ACQUISITIONS = ['cash' => 'Dibeli tunai/transfer', 'payable' => 'Dibeli kredit (hutang)', 'opening' => 'Aset lama (saldo awal baru)', 'existing' => 'Sudah tercatat di saldo awal impor'];

    public function bookValue(): string
    {
        return Dec::sub($this->cost, $this->accumulated_depreciation, 2);
    }

    /** Penyusutan per bulan (garis lurus). */
    public function monthly(): string
    {
        return Dec::div(Dec::sub($this->cost, $this->residual_value, 2), (string) max(1, $this->useful_life_months), 2);
    }

    public function depreciations()
    {
        return $this->hasMany(FixedAssetDepreciation::class);
    }

    public function cashAccount()
    {
        return $this->belongsTo(CashAccount::class)->withTrashed();
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
