<?php

namespace App\Models;

use App\Domain\Support\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

class Attachment extends Model
{
    use BelongsToBusiness;

    protected $guarded = ['id', 'business_id'];

    public function attachable()
    {
        return $this->morphTo();
    }
}
