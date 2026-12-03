<?php

namespace App\Models;

use App\Domain\Support\BelongsToBusiness;
use App\Domain\Support\TracksUser;
use Illuminate\Database\Eloquent\Model;

/** Query data tersimpan (Laporan › Query Data). */
class SavedQuery extends Model
{
    use BelongsToBusiness, TracksUser;

    protected $guarded = ['id', 'business_id'];

    protected $casts = ['definition' => 'array'];
}
