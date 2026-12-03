<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use Illuminate\Database\Eloquent\Model;

class Business extends Model
{
    use Auditable;

    protected $guarded = ['id', 'costing_method', 'costing_locked_at'];

    protected $casts = ['costing_locked_at' => 'datetime', 'locked_until' => 'date'];

    public function settings()
    {
        return $this->hasMany(BusinessSetting::class);
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        $row = $this->settings()->where('key', $key)->first();

        return $row ? $row->value : (config("business_defaults.$key") ?? $default);
    }
}
