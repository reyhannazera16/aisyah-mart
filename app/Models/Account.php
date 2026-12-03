<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

class Account extends Model
{
    use Auditable, BelongsToBusiness;

    public const TYPES = [
        'asset' => 'Aset', 'liability' => 'Kewajiban', 'equity' => 'Ekuitas', 'revenue' => 'Pendapatan', 'contra_revenue' => 'Pengurang pendapatan',
        'cogs' => 'Harga pokok penjualan', 'expense' => 'Beban', 'other_income' => 'Pendapatan lain', 'other_expense' => 'Beban lain',
    ];

    protected $guarded = ['id', 'business_id', 'system_key'];

    protected $casts = ['is_postable' => 'boolean', 'is_active' => 'boolean'];

    public function parent()
    {
        return $this->belongsTo(Account::class, 'parent_id');
    }

    public function children()
    {
        return $this->hasMany(Account::class, 'parent_id');
    }
}
