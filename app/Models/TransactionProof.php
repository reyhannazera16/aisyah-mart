<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Support\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/** Bukti transaksi (gambar) + hasil deteksi otomatis + tautan ke transaksi. */
class TransactionProof extends Model
{
    use Auditable, BelongsToBusiness;

    public const TYPES = [
        'struk_belanja' => 'Struk belanja / nota kasir',
        'nota_pembelian' => 'Nota / faktur pembelian supplier',
        'faktur_pajak' => 'Faktur pajak',
        'invoice_penjualan' => 'Invoice / nota penjualan',
        'kuitansi' => 'Kuitansi',
        'bukti_transfer' => 'Bukti transfer bank',
        'bukti_qris_edc' => 'Bukti QRIS / EDC / e-wallet',
        'bukti_setoran' => 'Bukti setoran / tarik tunai',
        'tagihan' => 'Tagihan (listrik, air, internet, pulsa, sewa)',
        'slip_gaji' => 'Slip gaji / bukti bayar upah',
        'surat_jalan' => 'Surat jalan / tanda terima barang',
        'lainnya' => 'Dokumen transaksi lain',
        'bukan_bukti' => 'Bukan bukti transaksi',
    ];

    public const STATUSES = [
        'pending' => 'Menunggu diproses', 'processing' => 'Sedang dibaca', 'needs_review' => 'Perlu dicek', 'detected' => 'Terdeteksi',
        'confirmed' => 'Terverifikasi', 'manual' => 'Isi manual', 'failed' => 'Gagal dibaca', 'rejected' => 'Ditolak',
    ];

    /** Jenis transaksi yang bisa dibuktikan → label & URL detail. */
    public const PROOFABLE = [
        CashVoucher::class => ['key' => 'cash_voucher', 'label' => 'Voucher kas', 'url' => '/finance/vouchers/%d'],
        GoodsReceipt::class => ['key' => 'goods_receipt', 'label' => 'Penerimaan barang', 'url' => null],
        SupplierPayment::class => ['key' => 'supplier_payment', 'label' => 'Pembayaran supplier', 'url' => null],
        StockDocument::class => ['key' => 'stock_document', 'label' => 'Barang masuk/keluar', 'url' => null],
        SalePayment::class => ['key' => 'receivable_payment', 'label' => 'Pelunasan piutang', 'url' => null],
        DownPayment::class => ['key' => 'down_payment', 'label' => 'Uang muka', 'url' => null],
        Giro::class => ['key' => 'giro', 'label' => 'Cek/giro', 'url' => '/finance/giros'],
        AdjustmentNote::class => ['key' => 'adjustment_note', 'label' => 'Nota potong', 'url' => '/finance/notes'],
        PaymentBatch::class => ['key' => 'payment_batch', 'label' => 'Penerimaan/pembayaran banyak faktur', 'url' => null],
        Sale::class => ['key' => 'sale', 'label' => 'Penjualan', 'url' => '/sales/%d'],
    ];

    protected $guarded = ['id', 'business_id'];

    protected $hidden = ['raw'];

    protected function casts(): array
    {
        return [
            'doc_date' => 'date:Y-m-d', 'proof_date' => 'date:Y-m-d', 'items' => 'array', 'issues' => 'array', 'raw' => 'array',
            'subtotal' => 'decimal:2', 'discount' => 'decimal:2', 'tax' => 'decimal:2', 'total' => 'decimal:2',
            'detected_at' => 'datetime', 'linked_at' => 'datetime', 'confirmed_at' => 'datetime',
        ];
    }

    public function proofable(): MorphTo
    {
        return $this->morphTo();
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function isFinal(): bool
    {
        return in_array($this->status, ['confirmed', 'rejected'], true);
    }
}
