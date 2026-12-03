<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BusinessSetting extends Model
{
    protected $fillable = ['business_id', 'key', 'value'];

    protected $casts = ['value' => 'json'];
}
