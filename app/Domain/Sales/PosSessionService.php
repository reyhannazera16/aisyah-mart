<?php

namespace App\Domain\Sales;

use App\Domain\Accounting\AccountingPoster;
use App\Domain\Audit\AuditLogger;
use App\Domain\Finance\CashLedger;
use App\Domain\Inventory\InventoryException;
use App\Domain\Realtime\Realtime;
use App\Domain\Settings\NumberSequence;
use App\Domain\Support\Dec;
use App\Models\CashTransaction;
use App\Models\CashVoucher;
use App\Models\PosSession;
use App\Models\SalePayment;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Sesi kasir: buka (modal awal) → transaksi → tutup (hitung uang fisik, selisih dicatat ke kas).
 */
class PosSessionService
{
    public function __construct(private CashLedger $cash) {}

    public function open(int $warehouseId, int $cashAccountId, string $openingCash, ?int $terminalId = null): PosSession
    {
        return DB::transaction(function () use ($warehouseId, $cashAccountId, $openingCash, $terminalId) {
            if ($terminalId && PosSession::where('pos_terminal_id', $terminalId)->where('status', 'open')->lockForUpdate()->exists()) {
                throw new InventoryException('Terminal ini sedang dipakai kasir lain. Tutup dulu sesinya atau pilih terminal lain.');
            }
            if (PosSession::where('user_id', Auth::id())->where('status', 'open')->lockForUpdate()->exists()) {
                throw new InventoryException('Anda masih memiliki sesi kasir yang terbuka.');
            }
            // shift = urutan sesi hari ini di terminal yang sama (atau kasir yang sama bila tanpa terminal)
            $shift = PosSession::where($terminalId ? 'pos_terminal_id' : 'user_id', $terminalId ?: Auth::id())->whereDate('opened_at', now()->toDateString())->count() + 1;
            $session = PosSession::create([
                'number' => NumberSequence::next('pos_session'), 'shift' => min($shift, 255), 'user_id' => Auth::id(), 'pos_terminal_id' => $terminalId, 'warehouse_id' => $warehouseId, 'cash_account_id' => $cashAccountId,
                'opened_at' => now(), 'opening_cash' => Dec::round($openingCash, 2), 'status' => 'open',
            ]);
            AuditLogger::log('created', $session, "Kasir dibuka {$session->number}");
            Realtime::emit('session.opened', $session, ['number' => $session->number, 'terminal_id' => $session->pos_terminal_id]);

            return $session;
        });
    }

    /** Uang tunai yang seharusnya ada di laci = modal awal + tunai masuk − tunai keluar selama sesi. */
    public function expectedCash(PosSession $session): string
    {
        $cashIn = (string) SalePayment::whereHas('sale', fn ($q) => $q->where('pos_session_id', $session->id))
            ->where('is_void', false)->whereHas('method', fn ($q) => $q->where('type', 'cash'))->sum('amount');
        $refunds = (string) CashTransaction::where('cash_account_id', $session->cash_account_id)->where('type', 'sales_refund')
            ->where('created_by', $session->user_id)->whereBetween('date', [$session->opened_at, $session->closed_at ?? now()])->sum('amount');

        [$moveIn, $moveOut] = $this->cashMovements($session);

        return Dec::sub(Dec::add(Dec::add($session->opening_cash, $cashIn, 2), $moveIn, 2), Dec::add($refunds, $moveOut, 2), 2);
    }

    /**
     * Kas masuk/keluar selama shift (voucher kas yang ditandai sesi & sudah diposting).
     *
     * @return array{0: string, 1: string} [masuk, keluar]
     */
    public function cashMovements(PosSession $session): array
    {
        $rows = CashVoucher::where('pos_session_id', $session->id)->where('status', 'posted')->get(['type', 'amount', 'cash_account_id', 'to_cash_account_id']);
        $in = $rows->filter(fn ($v) => $v->type === 'transfer' && (int) $v->to_cash_account_id === (int) $session->cash_account_id || $v->type === 'income')->sum('amount');
        $out = $rows->filter(fn ($v) => $v->type === 'expense' || $v->type === 'transfer' && (int) $v->cash_account_id === (int) $session->cash_account_id)->sum('amount');

        return [Dec::round((string) $in, 2), Dec::round((string) $out, 2)];
    }

    public function summary(PosSession $session): array
    {
        $byMethod = SalePayment::query()->join('payment_methods', 'payment_methods.id', '=', 'sale_payments.payment_method_id')
            ->whereHas('sale', fn ($q) => $q->where('pos_session_id', $session->id))->where('sale_payments.is_void', false)
            ->groupBy('payment_methods.name')->selectRaw('payment_methods.name, SUM(sale_payments.amount) as total')->pluck('total', 'name');
        $sales = $session->sales()->where('status', 'posted');

        return [
            'transactions' => (clone $sales)->count(),
            'omzet' => (string) (clone $sales)->sum('total'),
            'credit' => (string) (clone $sales)->sum('balance_due'),
            'voided' => $session->sales()->where('status', 'void')->count(),
            'by_method' => $byMethod,
            'cash_in' => $this->cashMovements($session)[0],
            'cash_out' => $this->cashMovements($session)[1],
            'expected_cash' => $this->expectedCash($session),
        ];
    }

    public function close(PosSession $session, string $counted, ?string $note): PosSession
    {
        return DB::transaction(function () use ($session, $counted, $note) {
            $s = PosSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
            if ($s->status !== 'open') {
                throw new InventoryException('Sesi sudah ditutup.');
            }
            if ($s->user_id !== Auth::id() && ! Auth::user()->can('finance.view') && ! Auth::user()->can('sale.pos_monitor')) {
                throw new InventoryException('Hanya kasir pemilik sesi, kepala kasir, atau bagian keuangan yang dapat menutup sesi.');
            }
            $expected = $this->expectedCash($s);
            $diff = Dec::sub($counted, $expected, 2);
            $s->forceFill(['closed_at' => now(), 'expected_cash' => $expected, 'counted_cash' => Dec::round($counted, 2), 'difference' => $diff, 'closing_note' => $note, 'status' => 'closed'])->saveQuietly();
            if (! Dec::isZero($diff)) {
                // selisih kas dicatat agar saldo kas sesuai uang fisik
                $tx = $this->cash->record($s->cash_account_id, Dec::isPositive($diff) ? 'in' : 'out', Dec::isPositive($diff) ? 'pos_over' : 'pos_short', Dec::isPositive($diff) ? $diff : Dec::neg($diff, 2), $s, $s->number, 'Selisih tutup kasir'.($note ? ': '.$note : ''));
                app(AccountingPoster::class)->posDifference($s, $tx);
            }
            AuditLogger::log('updated', $s, "Kasir ditutup {$s->number}", null, ['expected' => $expected, 'counted' => $counted, 'difference' => $diff], $note);
            Realtime::emit('session.closed', $s, ['number' => $s->number, 'terminal_id' => $s->pos_terminal_id]);

            return $s;
        });
    }
}
