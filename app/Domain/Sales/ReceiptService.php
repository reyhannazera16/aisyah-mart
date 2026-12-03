<?php

namespace App\Domain\Sales;

use App\Domain\Audit\AuditLogger;
use App\Domain\Inventory\InventoryException;
use App\Domain\Settings\NumberSequence;
use App\Models\Receipt;
use App\Models\ReceiptStatusLog;
use App\Models\Sale;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Resi transaksi & pelacakan status. Setiap perubahan status dicatat (waktu & petugas).
 */
class ReceiptService
{
    public const STATUSES = [
        'draft' => 'Draft', 'waiting_payment' => 'Menunggu pembayaran', 'paid' => 'Dibayar', 'processing' => 'Diproses', 'packed' => 'Dikemas',
        'shipped' => 'Dikirim', 'completed' => 'Selesai', 'cancelled' => 'Dibatalkan', 'returned' => 'Diretur',
    ];

    /** Transisi status manual yang diizinkan. */
    public const TRANSITIONS = [
        'draft' => ['waiting_payment', 'cancelled'],
        'waiting_payment' => ['processing', 'cancelled'],
        'paid' => ['processing', 'completed'],
        'processing' => ['packed', 'completed'],
        'packed' => ['shipped', 'completed'],
        'shipped' => ['completed', 'returned'],
        'completed' => ['returned'],
        'cancelled' => [],
        'returned' => [],
    ];

    public function createFor(Sale $sale, array $shipping = []): Receipt
    {
        $status = $sale->payment_status === 'paid' ? ($sale->source === 'pos' && empty($shipping['courier']) ? 'completed' : 'paid') : 'waiting_payment';
        $receipt = Receipt::create([
            'number' => NumberSequence::next('receipt'),
            'sale_id' => $sale->id,
            'status' => $status,
            'courier' => $shipping['courier'] ?? null,
            'tracking_number' => $shipping['tracking_number'] ?? null,
            'recipient_name' => $shipping['recipient_name'] ?? null,
            'recipient_phone' => $shipping['recipient_phone'] ?? null,
            'shipping_address' => $shipping['shipping_address'] ?? null,
            'token' => Str::random(32),
        ]);
        ReceiptStatusLog::create(['receipt_id' => $receipt->id, 'from_status' => null, 'to_status' => $status, 'note' => 'Resi dibuat', 'user_id' => Auth::id()]);

        return $receipt;
    }

    public function changeStatus(Receipt $receipt, string $to, ?string $note = null, array $shipping = []): Receipt
    {
        return DB::transaction(function () use ($receipt, $to, $note, $shipping) {
            $receipt = Receipt::whereKey($receipt->id)->lockForUpdate()->firstOrFail();
            $allowed = self::TRANSITIONS[$receipt->status] ?? [];
            if (! in_array($to, $allowed, true)) {
                throw new InventoryException('Status tidak dapat diubah dari "'.self::STATUSES[$receipt->status].'" ke "'.(self::STATUSES[$to] ?? $to).'".');
            }
            if ($to === 'cancelled' && $receipt->sale->status === 'posted') {
                throw new InventoryException('Untuk membatalkan resi, batalkan transaksi penjualannya.');
            }
            if ($to === 'shipped' && empty($shipping['tracking_number']) && ! $receipt->tracking_number) {
                throw new InventoryException('Isi no. resi kurir sebelum menandai dikirim.');
            }
            $from = $receipt->status;
            $receipt->fill(array_filter($shipping, fn ($v) => $v !== null && $v !== ''));
            $receipt->status = $to;
            $receipt->save();
            ReceiptStatusLog::create(['receipt_id' => $receipt->id, 'from_status' => $from, 'to_status' => $to, 'note' => $note, 'user_id' => Auth::id()]);
            AuditLogger::log('updated', $receipt, "Status resi {$receipt->number}: ".self::STATUSES[$from].' → '.self::STATUSES[$to], ['status' => $from], ['status' => $to], $note);

            return $receipt;
        });
    }

    /** Perubahan status otomatis akibat transaksi (lunas, batal, retur). */
    public function autoAdvance(Sale $sale, string $to, ?string $note = null, bool $force = false): void
    {
        $receipt = Receipt::where('sale_id', $sale->id)->lockForUpdate()->first();
        if (! $receipt || $receipt->status === $to) {
            return;
        }
        if (! $force && $to === 'paid' && $receipt->status !== 'waiting_payment') {
            return;
        }
        $from = $receipt->status;
        $receipt->update(['status' => $to]);
        ReceiptStatusLog::create(['receipt_id' => $receipt->id, 'from_status' => $from, 'to_status' => $to, 'note' => $note, 'user_id' => Auth::id()]);
    }
}
