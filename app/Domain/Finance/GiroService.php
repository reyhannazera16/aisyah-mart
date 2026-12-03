<?php

namespace App\Domain\Finance;

use App\Domain\Accounting\AccountingPoster;
use App\Domain\Accounting\JournalService;
use App\Domain\Audit\AuditLogger;
use App\Domain\Inventory\InventoryException;
use App\Domain\Settings\NumberSequence;
use App\Domain\Support\Dec;
use App\Domain\Support\TxDate;
use App\Models\Giro;
use App\Models\PurchaseInvoice;
use App\Models\Sale;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Cek/giro mundur.
 *  Diterima (in) : faktur pelanggan dianggap dibayar dengan giro → Dr Piutang Giro | Cr Piutang Usaha.
 *                  Cair: Dr Bank | Cr Piutang Giro.  Ditolak: Dr Piutang Usaha | Cr Piutang Giro (tagihan dibuka lagi).
 *  Diberikan (out): faktur supplier dibayar dengan giro → Dr Hutang Usaha | Cr Hutang Giro.
 *                  Cair: Dr Hutang Giro | Cr Bank.  Ditolak: Dr Hutang Giro | Cr Hutang Usaha.
 * Kas/bank baru bergerak saat giro cair, sesuai rekening koran.
 */
class GiroService
{
    public function __construct(private CashLedger $cash, private JournalService $journal, private AccountingPoster $poster) {}

    public function create(array $data): Giro
    {
        return DB::transaction(function () use ($data) {
            $in = $data['direction'] === 'in';
            $invoice = $in ? Sale::whereKey($data['invoice_id'])->lockForUpdate()->firstOrFail() : PurchaseInvoice::whereKey($data['invoice_id'])->lockForUpdate()->firstOrFail();
            if ($invoice->status !== 'posted') {
                throw new InventoryException('Faktur ini sudah dibatalkan.');
            }
            if ($in && (int) $invoice->customer_id !== (int) $data['customer_id'] || ! $in && (int) $invoice->supplier_id !== (int) $data['supplier_id']) {
                throw new InventoryException('Faktur bukan milik '.($in ? 'pelanggan' : 'supplier').' yang dipilih.');
            }
            $amount = Dec::round($data['amount'], 2);
            if (! Dec::isPositive($amount) || Dec::cmp($amount, $invoice->balance_due) > 0) {
                throw new InventoryException('Nominal giro melebihi sisa tagihan Rp'.number_format((float) $invoice->balance_due, 0, ',', '.').'.');
            }
            $giro = new Giro([
                'direction' => $data['direction'], 'instrument' => $data['instrument'] ?? 'giro', 'giro_number' => $data['giro_number'], 'bank_name' => $data['bank_name'] ?? null,
                'customer_id' => $in ? $invoice->customer_id : null, 'supplier_id' => $in ? null : $invoice->supplier_id,
                'date' => $data['date'], 'due_date' => $data['due_date'], 'amount' => $amount, 'cash_account_id' => $data['cash_account_id'] ?? null, 'notes' => $data['notes'] ?? null,
            ]);
            $giro->number = NumberSequence::next($in ? 'giro_in' : 'giro_out');
            $giro->invoice()->associate($invoice);
            $giro->forceFill(['status' => 'pending'])->save();

            $this->applyToInvoice($invoice, $amount);
            $lines = $in ? [['giro_receivable', $amount, 0], ['receivable', 0, $amount]] : [['payable', $amount, 0], ['giro_payable', 0, $amount]];
            $this->journal->post(TxDate::parse($data['date'])->toDateString(), ($in ? 'Giro diterima ' : 'Giro diberikan ')."{$giro->giro_number} untuk {$invoice->number}", 'voucher', $lines, $giro, $giro->number);
            AuditLogger::log('posted', $giro, ($in ? 'Giro masuk ' : 'Giro keluar ')."{$giro->number} Rp".number_format((float) $amount, 0, ',', '.')." ({$giro->partyName()}) untuk {$invoice->number}");

            return $giro;
        });
    }

    /** Giro cair: uang benar-benar masuk/keluar rekening. */
    public function clear(Giro $giro, int $cashAccountId, string $date): Giro
    {
        return DB::transaction(function () use ($giro, $cashAccountId, $date) {
            $g = $this->lockPending($giro);
            $in = $g->direction === 'in';
            $when = TxDate::parse($date);
            $g->forceFill(['status' => 'cleared', 'cash_account_id' => $cashAccountId, 'settled_date' => $when->toDateString()])->saveQuietly();
            $this->cash->record($cashAccountId, $in ? 'in' : 'out', $in ? 'giro_in' : 'giro_out', (string) $g->amount, $g, $g->number,
                ($in ? 'Giro cair dari ' : 'Giro cair ke ').$g->partyName()." ({$g->giro_number})", $when);
            $gl = $this->poster->cashGl($cashAccountId);
            $lines = $in ? [[$gl, $g->amount, 0], ['giro_receivable', 0, $g->amount]] : [['giro_payable', $g->amount, 0], [$gl, 0, $g->amount]];
            $this->journal->post($when->toDateString(), "Giro {$g->giro_number} cair", 'voucher', $lines, $g, $g->number);
            AuditLogger::log('updated', $g, "Giro {$g->number} cair", ['status' => 'pending'], ['status' => 'cleared']);

            return $g;
        });
    }

    /** Giro ditolak bank (saldo kosong, dll): tagihan dibuka kembali. */
    public function bounce(Giro $giro, string $reason, string $date): Giro
    {
        return DB::transaction(function () use ($giro, $reason, $date) {
            $g = $this->lockPending($giro);
            $in = $g->direction === 'in';
            $invoice = $g->invoice()->lockForUpdate()->first();
            $this->applyToInvoice($invoice, Dec::neg($g->amount, 2));
            $lines = $in ? [['receivable', $g->amount, 0], ['giro_receivable', 0, $g->amount]] : [['giro_payable', $g->amount, 0], ['payable', 0, $g->amount]];
            $this->journal->post(TxDate::parse($date)->toDateString(), "Giro {$g->giro_number} ditolak: {$reason}", 'voucher', $lines, $g, $g->number);
            $g->forceFill(['status' => 'bounced', 'settled_date' => $date, 'status_reason' => $reason])->saveQuietly();
            AuditLogger::log('updated', $g, "Giro {$g->number} ditolak bank; tagihan {$invoice->number} dibuka lagi", ['status' => 'pending'], ['status' => 'bounced'], $reason);

            return $g;
        });
    }

    /** Batal karena salah input (sebelum cair): jurnal dibalik & tagihan kembali. */
    public function void(Giro $giro, string $reason): Giro
    {
        return DB::transaction(function () use ($giro, $reason) {
            $g = $this->lockPending($giro);
            $invoice = $g->invoice()->lockForUpdate()->first();
            $this->applyToInvoice($invoice, Dec::neg($g->amount, 2));
            $this->journal->reverseFor($g, $reason);
            $g->forceFill(['status' => 'void', 'status_reason' => $reason])->saveQuietly();
            AuditLogger::log('voided', $g, "Giro {$g->number} dibatalkan", ['status' => 'pending'], ['status' => 'void'], $reason);

            return $g;
        });
    }

    private function lockPending(Giro $giro): Giro
    {
        $g = Giro::whereKey($giro->id)->lockForUpdate()->firstOrFail();
        if ($g->status !== 'pending') {
            throw new InventoryException('Giro ini sudah '.mb_strtolower(Giro::STATUSES[$g->status]).'.');
        }

        return $g;
    }

    /** Kurangi (positif) atau kembalikan (negatif) sisa tagihan faktur. */
    private function applyToInvoice(Model $invoice, string $amount): void
    {
        $paid = Dec::add($invoice->paid_amount, $amount, 2);
        $balance = Dec::sub($invoice->balance_due, $amount, 2);
        $invoice->forceFill(['paid_amount' => $paid, 'balance_due' => $balance,
            'payment_status' => Dec::isZero($balance) ? 'paid' : (Dec::isPositive($paid) ? 'partial' : 'unpaid')])->saveQuietly();
    }
}
