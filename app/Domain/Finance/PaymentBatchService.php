<?php

namespace App\Domain\Finance;

use App\Domain\Audit\AuditLogger;
use App\Domain\Inventory\InventoryException;
use App\Domain\Purchasing\PurchasingService;
use App\Domain\Sales\SaleService;
use App\Domain\Settings\NumberSequence;
use App\Domain\Support\Dec;
use App\Models\PaymentBatch;
use App\Models\PaymentMethod;
use App\Models\PurchaseInvoice;
use App\Models\Sale;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Penerimaan piutang / pembayaran hutang untuk banyak faktur dalam satu dokumen (seperti Beecloud Kas/Bank ›
 * Penerimaan & Pembayaran). Setiap baris tetap dibukukan lewat jalur pelunasan per faktur yang sama
 * (jurnal, mutasi kas, status lunas, audit), lalu dikelompokkan di bawah satu nomor dokumen.
 */
class PaymentBatchService
{
    public function __construct(private SaleService $sales, private PurchasingService $purchasing) {}

    /**
     * @param array{type:string, customer_id?:int, supplier_id?:int, payment_method_id?:int, cash_account_id?:int, date:string,
     *     reference?:?string, notes?:?string, lines: list<array{invoice_id:int, amount:string|float|int}>} $data
     */
    public function create(array $data): PaymentBatch
    {
        $receivable = $data['type'] === 'receivable';
        $lines = collect($data['lines'] ?? [])->map(fn ($l) => ['invoice_id' => (int) $l['invoice_id'], 'amount' => Dec::round((string) ($l['amount'] ?: '0'), 2)])
            ->filter(fn ($l) => Dec::isPositive($l['amount']))->values();
        if ($lines->isEmpty()) {
            throw new InventoryException('Isi jumlah bayar minimal pada satu faktur.');
        }
        if ($lines->pluck('invoice_id')->duplicates()->isNotEmpty()) {
            throw new InventoryException('Satu faktur hanya boleh muncul sekali dalam satu dokumen.');
        }

        return DB::transaction(function () use ($data, $lines, $receivable) {
            $method = null;
            $accountId = $data['cash_account_id'] ?? null;
            if ($receivable) {
                $method = PaymentMethod::findOrFail($data['payment_method_id']);
                if ($method->type === 'credit') {
                    throw new InventoryException('Pilih cara bayar tunai/non-tunai, bukan tempo.');
                }
                $accountId ??= $method->cash_account_id ?? throw new InventoryException('Pilih akun kas/bank penerima.');
            } elseif (! $accountId) {
                throw new InventoryException('Pilih akun kas/bank pembayar.');
            }

            $batch = PaymentBatch::create([
                'number' => NumberSequence::next($receivable ? 'payment_receipt' : 'payment_batch'), 'type' => $data['type'],
                'customer_id' => $receivable ? $data['customer_id'] : null, 'supplier_id' => $receivable ? null : $data['supplier_id'],
                'payment_method_id' => $method?->id, 'cash_account_id' => $accountId, 'date' => $data['date'],
                'reference' => $data['reference'] ?? null, 'notes' => $data['notes'] ?? null, 'created_by' => Auth::id(),
            ]);
            // tanggal hari ini memakai jam sekarang agar urutan mutasi kas tetap wajar
            $payDate = $data['date'] === now()->toDateString() ? null : $data['date'];
            $total = '0';
            foreach ($lines as $l) {
                if ($receivable) {
                    $sale = Sale::whereKey($l['invoice_id'])->where('customer_id', $data['customer_id'])->first()
                        ?? throw new InventoryException('Ada faktur yang bukan milik pelanggan ini.');
                    $this->sales->payReceivable($sale, ['amount' => $l['amount'], 'payment_method_id' => $method->id, 'cash_account_id' => $accountId,
                        'date' => $payDate, 'reference' => $data['reference'] ?: $batch->number, 'payment_batch_id' => $batch->id]);
                } else {
                    $inv = PurchaseInvoice::whereKey($l['invoice_id'])->where('supplier_id', $data['supplier_id'])->first()
                        ?? throw new InventoryException('Ada faktur yang bukan milik supplier ini.');
                    $this->purchasing->pay($inv, ['amount' => $l['amount'], 'cash_account_id' => $accountId, 'date' => $data['date'],
                        'reference' => $data['reference'] ?: $batch->number, 'notes' => "Bagian dari {$batch->number}", 'payment_batch_id' => $batch->id]);
                }
                $total = Dec::add($total, $l['amount'], 2);
            }
            $batch->forceFill(['total' => $total, 'invoice_count' => $lines->count()])->saveQuietly();
            AuditLogger::log('payment', $batch, PaymentBatch::TYPES[$batch->type]." {$batch->number} untuk {$lines->count()} faktur", null, ['total' => $total]);

            return $batch;
        });
    }
}
