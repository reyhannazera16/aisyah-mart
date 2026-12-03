<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

/** Tag bebas pada transaksi (nama tag disimpan di kolom JSON `tags` dokumen). */
class Tag extends Model
{
    use Auditable, BelongsToBusiness;

    protected $guarded = ['id', 'business_id'];
}
