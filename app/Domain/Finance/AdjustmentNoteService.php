<?php

namespace App\Domain\Finance;

use App\Domain\Accounting\JournalService;
use App\Domain\Audit\AuditLogger;
use App\Domain\Inventory\InventoryException;
use App\Domain\Settings\NumberSequence;
use App\Domain\Support\Dec;
use App\Models\Account;
use App\Models\AdjustmentNote;
use App\Models\PurchaseInvoice;
use App\Models\Sale;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Nota potong — mengurangi tagihan tanpa ada barang yang kembali.
 *  Nota kredit pelanggan : Dr Diskon Penjualan (atau akun beban pilihan) | Cr Piutang Usaha.
 *  Nota debit supplier   : Dr Hutang Usaha | Cr Potongan Pembelian (atau akun pilihan).
 * Untuk barang yang dikembalikan gunakan retur (stok ikut bergerak).
 */
class AdjustmentNoteService
{
    public const CUSTOMER_ACCOUNT_TYPES = ['contra_revenue', 'expense', 'other_expense'];

    public const SUPPLIER_ACCOUNT_TYPES = ['other_income', 'cogs'];

    public function __construct(private JournalService $journal) {}

    public function create(array $data): AdjustmentNote
    {
        return DB::transaction(function () use ($data) {
            $customer = $data['party_type'] === 'customer';
            $invoice = $customer ? Sale::whereKey($data['invoice_id'])->lockForUpdate()->firstOrFail() : PurchaseInvoice::whereKey($data['invoice_id'])->lockForUpdate()->firstOrFail();
            if ($invoice->status !== 'posted') {
                throw new InventoryException('Faktur ini sudah dibatalkan.');
            }
            if ($customer && ! $invoice->customer_id) {
                throw new InventoryException('Nota kredit hanya untuk faktur yang memiliki pelanggan.');
            }
            $amount = Dec::round($data['amount'], 2);
            if (! Dec::isPositive($amount) || Dec::cmp($amount, $invoice->balance_due) > 0) {
                throw new InventoryException('Nominal nota melebihi sisa tagihan Rp'.number_format((float) $invoice->balance_due, 0, ',', '.').'.');
            }
            $accountId = $data['account_id'] ?? null;
            $allowed = $customer ? self::CUSTOMER_ACCOUNT_TYPES : self::SUPPLIER_ACCOUNT_TYPES;
            $account = $accountId ? Account::whereKey($accountId)->where('is_postable', true)->whereIn('type', $allowed)->first() : null;
            if ($accountId && ! $account) {
                throw new InventoryException('Akun lawan tidak sesuai untuk nota ini.');
            }
            $accountId = $account?->id ?? $this->journal->accountId($customer ? 'sales_discount' : 'purchase_discount');

            $note = new AdjustmentNote([
                'party_type' => $data['party_type'], 'customer_id' => $customer ? $invoice->customer_id : null, 'supplier_id' => $customer ? null : $invoice->supplier_id,
                'date' => $data['date'], 'amount' => $amount, 'account_id' => $accountId, 'reason' => $data['reason'],
            ]);
            $note->number = NumberSequence::next($customer ? 'credit_note' : 'debit_note');
            $note->invoice()->associate($invoice);
            $note->forceFill(['status' => 'posted'])->save();

            $this->adjust($invoice, $amount);
            $lines = $customer ? [[$accountId, $amount, 0, $data['reason']], ['receivable', 0, $amount]] : [['payable', $amount, 0], [$accountId, 0, $amount, $data['reason']]];
            $this->journal->post($note->date->toDateString(), ($customer ? 'Nota kredit ' : 'Nota debit ')."{$note->number} atas {$invoice->number}: {$data['reason']}", 'voucher', $lines, $note, $note->number);
            AuditLogger::log('posted', $note, AdjustmentNote::TYPES[$note->party_type]." {$note->number} Rp".number_format((float) $amount, 0, ',', '.')." atas {$invoice->number}", null, null, $data['reason']);

            return $note;
        });
    }

    public function void(AdjustmentNote $note, string $reason): AdjustmentNote
    {
        return DB::transaction(function () use ($note, $reason) {
            $n = AdjustmentNote::whereKey($note->id)->lockForUpdate()->firstOrFail();
            if ($n->status !== 'posted') {
                throw new InventoryException('Nota ini sudah dibatalkan.');
            }
            $invoice = $n->invoice()->lockForUpdate()->first();
            if ($invoice->status !== 'posted') {
                throw new InventoryException('Faktur asal sudah dibatalkan.');
            }
            $this->adjust($invoice, Dec::neg($n->amount, 2));
            $this->journal->reverseFor($n, $reason);
            $n->forceFill(['status' => 'void', 'voided_by' => Auth::id(), 'voided_at' => now(), 'void_reason' => $reason])->saveQuietly();
            AuditLogger::log('voided', $n, "Nota {$n->number} dibatalkan; tagihan {$invoice->number} kembali", ['status' => 'posted'], ['status' => 'void'], $reason);

            return $n;
        });
    }

    /** Kurangi (positif) atau kembalikan (negatif) sisa tagihan karena nota potong. */
    private function adjust(Model $invoice, string $amount): void
    {
        $balance = Dec::sub($invoice->balance_due, $amount, 2);
        $invoice->forceFill(['adjusted_amount' => Dec::add($invoice->adjusted_amount, $amount, 2), 'balance_due' => $balance,
            'payment_status' => Dec::isZero($balance) ? 'paid' : (Dec::isPositive($invoice->paid_amount) ? 'partial' : 'unpaid')])->saveQuietly();
    }
}
