<?php

namespace App\Domain\Accounting;

use App\Domain\Audit\AuditLogger;
use App\Domain\Finance\CashLedger;
use App\Domain\Inventory\InventoryException;
use App\Domain\Settings\NumberSequence;
use App\Domain\Support\CurrentBusiness;
use App\Domain\Support\Dec;
use App\Domain\Support\Tagging;
use App\Models\Account;
use App\Models\CashVoucher;
use App\Models\ExpenseCategory;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Voucher kas:
 *  - Biaya       : Dr akun beban (dari kategori) | Cr Kas   (bisa butuh persetujuan)
 *  - Pendapatan  : Dr Kas | Cr Pendapatan lain-lain (atau akun pendapatan pilihan)
 *  - Transfer    : Dr Kas tujuan | Cr Kas asal
 *  - Saldo awal  : Dr Kas | Cr Ekuitas Saldo Awal
 */
class CashVoucherService
{
    private const PREFIX = ['expense' => 'expense', 'income' => 'cash_in', 'transfer' => 'cash_transfer', 'opening' => 'cash_in'];

    public function __construct(private CashLedger $cash, private JournalService $journal, private AccountingPoster $poster) {}

    public function create(array $data): CashVoucher
    {
        return DB::transaction(function () use ($data) {
            $type = $data['type'];
            $accountId = $data['account_id'] ?? null;
            if ($type === 'expense') {
                $category = ExpenseCategory::findOrFail($data['expense_category_id']);
                $accountId = $category->account_id;
            }
            if ($type === 'income') {
                $accountId ??= Account::where('system_key', 'other_income')->value('id');
            }
            if ($type === 'transfer' && (int) $data['cash_account_id'] === (int) ($data['to_cash_account_id'] ?? 0)) {
                throw new InventoryException('Akun asal dan tujuan transfer tidak boleh sama.');
            }

            $voucher = CashVoucher::create([
                'number' => NumberSequence::next(self::PREFIX[$type]), 'type' => $type, 'date' => $data['date'], 'cash_account_id' => $data['cash_account_id'],
                'to_cash_account_id' => $type === 'transfer' ? $data['to_cash_account_id'] : null, 'expense_category_id' => $data['expense_category_id'] ?? null,
                'account_id' => $accountId, 'supplier_id' => $data['supplier_id'] ?? null, 'amount' => Dec::round($data['amount'], 2),
                'description' => $data['description'], 'reference' => $data['reference'] ?? null, 'pos_session_id' => $data['pos_session_id'] ?? null,
            ] + Tagging::extract($data));

            $business = CurrentBusiness::get();
            $needsApproval = $type === 'expense' && $business->setting('expense_approval', false)
                && Dec::cmp($voucher->amount, (string) $business->setting('expense_approval_threshold', 0)) >= 0
                && ! Auth::user()->can('finance.expense_approve');

            if ($needsApproval) {
                $voucher->forceFill(['status' => 'pending'])->saveQuietly();
                AuditLogger::log('created', $voucher, "Biaya {$voucher->number} menunggu persetujuan");

                return $voucher;
            }

            return $this->postVoucher($voucher, autoApproved: true);
        });
    }

    public function approve(CashVoucher $voucher): CashVoucher
    {
        return DB::transaction(function () use ($voucher) {
            $v = CashVoucher::whereKey($voucher->id)->lockForUpdate()->firstOrFail();
            if ($v->status !== 'pending') {
                throw new InventoryException('Voucher ini tidak sedang menunggu persetujuan.');
            }
            if ($v->created_by === Auth::id()) {
                throw new InventoryException('Biaya tidak dapat disetujui oleh pembuatnya sendiri.');
            }

            return $this->postVoucher($v);
        });
    }

    public function reject(CashVoucher $voucher, string $reason): CashVoucher
    {
        return DB::transaction(function () use ($voucher, $reason) {
            $v = CashVoucher::whereKey($voucher->id)->lockForUpdate()->firstOrFail();
            if ($v->status !== 'pending') {
                throw new InventoryException('Voucher ini tidak sedang menunggu persetujuan.');
            }
            $v->forceFill(['status' => 'rejected', 'reject_reason' => $reason, 'approved_by' => Auth::id(), 'approved_at' => now()])->saveQuietly();
            AuditLogger::log('updated', $v, "Biaya {$v->number} ditolak", ['status' => 'pending'], ['status' => 'rejected'], $reason);

            return $v;
        });
    }

    public function void(CashVoucher $voucher, string $reason): CashVoucher
    {
        return DB::transaction(function () use ($voucher, $reason) {
            $v = CashVoucher::whereKey($voucher->id)->lockForUpdate()->firstOrFail();
            if ($v->status !== 'posted') {
                throw new InventoryException('Hanya voucher yang sudah diposting yang dapat dibatalkan.');
            }
            $this->cash->reverseFor($v, "Batal {$v->number}: {$reason}");
            $this->journal->reverseFor($v, $reason);
            $v->forceFill(['status' => 'void', 'voided_by' => Auth::id(), 'voided_at' => now(), 'void_reason' => $reason])->saveQuietly();
            AuditLogger::log('voided', $v, "Voucher {$v->number} dibatalkan", ['status' => 'posted'], ['status' => 'void'], $reason);

            return $v;
        });
    }

    private function postVoucher(CashVoucher $v, bool $autoApproved = false): CashVoucher
    {
        $date = $v->date;
        $amount = (string) $v->amount;
        $label = CashVoucher::TYPES[$v->type];
        $cashGl = $this->poster->cashGl($v->cash_account_id);

        switch ($v->type) {
            case 'expense':
                $this->cash->record($v->cash_account_id, 'out', 'expense', $amount, $v, $v->number, $v->description, $date);
                $lines = [[$v->account_id, $amount, 0, $v->description], [$cashGl, 0, $amount]];
                break;
            case 'income':
                $this->cash->record($v->cash_account_id, 'in', 'other_income', $amount, $v, $v->number, $v->description, $date);
                $lines = [[$cashGl, $amount, 0], [$v->account_id, 0, $amount, $v->description]];
                break;
            case 'opening':
                $this->cash->record($v->cash_account_id, 'in', 'opening', $amount, $v, $v->number, 'Saldo awal kas', $date);
                $lines = [[$cashGl, $amount, 0], ['opening_equity', 0, $amount]];
                break;
            case 'transfer':
                $this->cash->record($v->cash_account_id, 'out', 'transfer_out', $amount, $v, $v->number, $v->description, $date);
                $this->cash->record($v->to_cash_account_id, 'in', 'transfer_in', $amount, $v, $v->number, $v->description, $date);
                $lines = [[$this->poster->cashGl($v->to_cash_account_id), $amount, 0], [$cashGl, 0, $amount]];
                break;
            default:
                throw new InventoryException('Jenis voucher tidak dikenal.');
        }
        $this->journal->post($date->toDateString(), "{$label} {$v->number}: {$v->description}", 'voucher', $lines, $v, $v->number);

        $v->forceFill(['status' => 'posted', 'approved_by' => Auth::id(), 'approved_at' => now()])->saveQuietly();
        AuditLogger::log('posted', $v, "{$label} {$v->number} diposting".($autoApproved ? '' : ' (disetujui)'), null, ['amount' => $amount]);

        return $v;
    }
}
