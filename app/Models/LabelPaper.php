<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

/** Ukuran kertas label: label barcode (roll/A4) atau label rak harga. */
class LabelPaper extends Model
{
    use Auditable, BelongsToBusiness;

    protected $guarded = ['id', 'business_id'];

    protected $casts = ['is_active' => 'boolean', 'label_width' => 'decimal:1', 'label_height' => 'decimal:1', 'gap' => 'decimal:1', 'margin' => 'decimal:1', 'columns' => 'integer'];
}
