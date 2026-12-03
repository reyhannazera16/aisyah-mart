<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReceiptStatusLog extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = ['created_at' => 'datetime'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
