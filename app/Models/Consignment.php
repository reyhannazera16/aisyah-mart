<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use App\Domain\Support\TracksUser;
use Illuminate\Database\Eloquent\Model;

/** Konsinyasi: terima titipan, retur titipan, dan setoran (penagihan barang titipan yang terjual). */
class Consignment extends Model
{
    use Auditable, BelongsToBusiness, TracksUser;

    protected $guarded = ['id', 'business_id'];

    protected $casts = ['date' => 'date', 'period_from' => 'date', 'period_to' => 'date', 'total' => 'decimal:2'];

    public const TYPES = ['receipt' => 'Terima titipan', 'return' => 'Retur titipan', 'settlement' => 'Setoran penjualan titipan'];

    public function items()
    {
        return $this->hasMany(ConsignmentItem::class);
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class)->withTrashed();
    }

    public function invoice()
    {
        return $this->belongsTo(PurchaseInvoice::class, 'purchase_invoice_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
