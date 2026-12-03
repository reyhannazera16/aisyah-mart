<?php

namespace App\Models;

use App\Domain\Support\BelongsToBusiness;
use App\Domain\Support\HasProjectTags;
use Illuminate\Database\Eloquent\Model;

/** Jurnal umum (append-only). Koreksi dengan jurnal pembalik. */
class JournalEntry extends Model
{
    use BelongsToBusiness, HasProjectTags;

    public const UPDATED_AT = null;

    public const SOURCES = [
        'sale' => 'Penjualan', 'sale_payment' => 'Pelunasan piutang', 'sales_return' => 'Retur penjualan', 'goods_receipt' => 'Pembelian',
        'supplier_payment' => 'Pembayaran hutang', 'purchase_return' => 'Retur pembelian', 'stock' => 'Persediaan', 'pos' => 'Kasir',
        'voucher' => 'Kas & bank', 'manual' => 'Jurnal umum', 'reversal' => 'Pembalik', 'closing' => 'Tutup buku', 'opening' => 'Saldo awal',
    ];

    protected $guarded = ['id'];

    protected $casts = ['date' => 'date', 'created_at' => 'datetime', 'total' => 'decimal:2', 'is_reversed' => 'boolean'];

    protected static function booted(): void
    {
        static::deleting(fn () => false);
    }

    public function lines()
    {
        return $this->hasMany(JournalEntryLine::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reference()
    {
        return $this->morphTo();
    }
}
