<?php

namespace App\Domain\Finance;

use App\Domain\Accounting\CashVoucherService;
use App\Domain\Accounting\ChartOfAccounts;
use App\Domain\Audit\AuditLogger;
use App\Domain\Inventory\InventoryException;
use App\Domain\Support\CurrentBusiness;
use App\Domain\Support\Dec;
use App\Models\Account;
use App\Models\BankReconciliation;
use App\Models\CashTransaction;
use App\Models\CashVoucher;
use App\Models\ExpenseCategory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Rekonsiliasi bank: cocokkan mutasi buku (cash_transactions) dengan rekening koran.
 * Saldo cair = semua mutasi yang sudah pernah direkonsiliasi + yang dicentang sekarang.
 * Selesai hanya bila saldo cair = saldo rekening koran (selisih 0). Biaya admin/bunga yang
 * belum dicatat bisa ditambahkan langsung dari layar ini (membuat voucher kas).
 * Pasangan transaksi yang dibatalkan (asli + pembaliknya) saling meniadakan, jadi dicocokkan otomatis.
 */
class BankReconciliationService
{
    public function __construct(private CashVoucherService $vouchers) {}

    public function start(array $data): BankReconciliation
    {
        return DB::transaction(function () use ($data) {
            $accountId = (int) $data['cash_account_id'];
            if (BankReconciliation::where('cash_account_id', $accountId)->where('status', 'draft')->exists()) {
                throw new InventoryException('Masih ada rekonsiliasi draft untuk akun ini. Selesaikan atau hapus dulu.');
            }
            $last = BankReconciliation::where('cash_account_id', $accountId)->where('status', 'completed')->latest('statement_date')->first();
            if ($last && $data['statement_date'] <= $last->statement_date->toDateString()) {
                throw new InventoryException('Tanggal rekening koran harus setelah rekonsiliasi terakhir ('.$last->statement_date->format('d/m/Y').').');
            }
            $rec = BankReconciliation::create([
                'cash_account_id' => $accountId, 'statement_date' => $data['statement_date'], 'statement_balance' => Dec::round($data['statement_balance'], 2),
                'opening_balance' => $this->reconciledSum($accountId), 'notes' => $data['notes'] ?? null,
            ]);
            $rec->forceFill(['status' => 'draft'])->saveQuietly();
            AuditLogger::log('created', $rec, "Rekonsiliasi {$rec->cashAccount?->name} per {$rec->statement_date->format('d/m/Y')} dimulai");

            return $rec;
        });
    }

    /** Mutasi yang bisa dicentang: belum direkonsiliasi, sampai tanggal rekening koran, bukan pasangan batal. */
    public function candidates(BankReconciliation $rec): Builder
    {
        return CashTransaction::where('cash_account_id', $rec->cash_account_id)
            ->where('date', '<=', $rec->statement_date->toDateString().' 23:59:59')
            ->where(fn ($q) => $q->whereNull('reconciled_at')->where(fn ($w) => $w->whereNull('bank_reconciliation_id')->orWhere('bank_reconciliation_id', $rec->id)))
            ->whereNotIn('id', $this->voidPairs($rec)->all());
    }

    /** Simpan centang (draft). */
    public function select(BankReconciliation $rec, array $ids): BankReconciliation
    {
        $this->assertDraft($rec);

        return DB::transaction(function () use ($rec, $ids) {
            $ids = array_map('intval', $ids);
            $valid = $this->candidates($rec)->whereIn('id', $ids)->pluck('id')->all();
            CashTransaction::where('bank_reconciliation_id', $rec->id)->whereNull('reconciled_at')->whereNotIn('id', $valid)->update(['bank_reconciliation_id' => null]);
            CashTransaction::whereIn('id', $valid)->update(['bank_reconciliation_id' => $rec->id]);
            $rec->forceFill(['cleared_balance' => $this->clearedBalance($rec)])->saveQuietly();

            return $rec;
        });
    }

    /** Catat biaya administrasi bank / pendapatan bunga yang tertera di rekening koran lalu centang otomatis. */
    public function adjust(BankReconciliation $rec, string $kind, string $amount, string $date, ?string $description): CashVoucher
    {
        $this->assertDraft($rec);

        return DB::transaction(function () use ($rec, $kind, $amount, $date, $description) {
            ChartOfAccounts::ensure(CurrentBusiness::id());
            $fee = $kind === 'fee';
            $data = ['type' => $fee ? 'expense' : 'income', 'date' => $date, 'cash_account_id' => $rec->cash_account_id, 'amount' => $amount,
                'description' => $description ?: ($fee ? 'Biaya administrasi bank' : 'Pendapatan bunga bank').' (rekonsiliasi '.$rec->statement_date->format('d/m/Y').')'];
            if ($fee) {
                $bankAccount = Account::where('system_key', 'exp_bank')->value('id');
                $data['expense_category_id'] = ExpenseCategory::where('account_id', $bankAccount)->value('id')
                    ?? ExpenseCategory::create(['name' => 'Biaya administrasi bank', 'account_id' => $bankAccount])->id;
            }
            $v = $this->vouchers->create($data);
            if ($v->status !== 'posted') {
                throw new InventoryException("Voucher {$v->number} menunggu persetujuan biaya, jadi belum bisa dicentang. Minta atasan menyetujuinya dulu.");
            }
            CashTransaction::where('reference_type', $v->getMorphClass())->where('reference_id', $v->id)->update(['bank_reconciliation_id' => $rec->id]);
            $rec->forceFill(['cleared_balance' => $this->clearedBalance($rec)])->saveQuietly();

            return $v;
        });
    }

    public function complete(BankReconciliation $rec): BankReconciliation
    {
        return DB::transaction(function () use ($rec) {
            $rec = BankReconciliation::whereKey($rec->id)->lockForUpdate()->firstOrFail();
            $this->assertDraft($rec);
            $cleared = $this->clearedBalance($rec);
            $diff = Dec::sub($rec->statement_balance, $cleared, 2);
            if (! Dec::isZero($diff)) {
                throw new InventoryException('Masih ada selisih Rp'.number_format((float) $diff, 0, ',', '.').'. Centang mutasi yang ada di rekening koran atau catat biaya/bunga bank yang belum masuk.');
            }
            $now = now();
            CashTransaction::where('bank_reconciliation_id', $rec->id)->update(['reconciled_at' => $now]);
            // pasangan batal (asli + pembalik) ikut ditandai cocok; jumlahnya nol
            CashTransaction::whereIn('id', $this->voidPairs($rec)->all())->update(['bank_reconciliation_id' => $rec->id, 'reconciled_at' => $now]);
            $rec->forceFill(['status' => 'completed', 'cleared_balance' => $cleared, 'completed_by' => Auth::id(), 'completed_at' => $now])->saveQuietly();
            AuditLogger::log('posted', $rec, "Rekonsiliasi {$rec->cashAccount?->name} per {$rec->statement_date->format('d/m/Y')} selesai (saldo Rp".number_format((float) $cleared, 0, ',', '.').')');

            return $rec;
        });
    }

    /** Buka kembali rekonsiliasi terakhir (mis. salah centang). */
    public function reopen(BankReconciliation $rec): BankReconciliation
    {
        return DB::transaction(function () use ($rec) {
            $latest = BankReconciliation::where('cash_account_id', $rec->cash_account_id)->where('status', 'completed')->latest('statement_date')->value('id');
            if ($rec->status !== 'completed' || $latest !== $rec->id) {
                throw new InventoryException('Hanya rekonsiliasi terakhir yang sudah selesai yang bisa dibuka kembali.');
            }
            if (BankReconciliation::where('cash_account_id', $rec->cash_account_id)->where('status', 'draft')->exists()) {
                throw new InventoryException('Hapus dulu rekonsiliasi draft yang lebih baru.');
            }
            CashTransaction::where('bank_reconciliation_id', $rec->id)->update(['reconciled_at' => null]);
            $rec->forceFill(['status' => 'draft', 'completed_by' => null, 'completed_at' => null])->saveQuietly();
            AuditLogger::log('updated', $rec, 'Rekonsiliasi dibuka kembali', ['status' => 'completed'], ['status' => 'draft']);

            return $rec;
        });
    }

    public function delete(BankReconciliation $rec): void
    {
        $this->assertDraft($rec);
        DB::transaction(function () use ($rec) {
            CashTransaction::where('bank_reconciliation_id', $rec->id)->whereNull('reconciled_at')->update(['bank_reconciliation_id' => null]);
            $rec->delete();
        });
    }

    public function clearedBalance(BankReconciliation $rec): string
    {
        $ticked = (string) CashTransaction::where('cash_account_id', $rec->cash_account_id)->where('bank_reconciliation_id', $rec->id)->whereNull('reconciled_at')
            ->selectRaw("COALESCE(SUM(CASE WHEN direction = 'in' THEN amount ELSE -amount END), 0) as s")->value('s');

        return Dec::add($this->reconciledSum($rec->cash_account_id), $ticked, 2);
    }

    /** Saldo semua mutasi yang sudah direkonsiliasi sebelumnya. */
    public function reconciledSum(int $accountId): string
    {
        return Dec::round((string) CashTransaction::where('cash_account_id', $accountId)->whereNotNull('reconciled_at')
            ->selectRaw("COALESCE(SUM(CASE WHEN direction = 'in' THEN amount ELSE -amount END), 0) as s")->value('s'), 2);
    }

    /** ID transaksi asli + pembaliknya yang sama-sama belum direkonsiliasi dan jatuh sebelum tanggal rekening koran. */
    private function voidPairs(BankReconciliation $rec)
    {
        $until = $rec->statement_date->toDateString().' 23:59:59';
        $reversals = CashTransaction::where('cash_account_id', $rec->cash_account_id)->whereNotNull('reversal_of_id')->whereNull('reconciled_at')
            ->where('date', '<=', $until)->get(['id', 'reversal_of_id']);
        if ($reversals->isEmpty()) {
            return collect();
        }
        $originals = CashTransaction::whereIn('id', $reversals->pluck('reversal_of_id'))->whereNull('reconciled_at')->where('date', '<=', $until)->pluck('id')->flip();

        return $reversals->filter(fn ($r) => $originals->has($r->reversal_of_id))->flatMap(fn ($r) => [$r->id, $r->reversal_of_id])->values();
    }

    private function assertDraft(BankReconciliation $rec): void
    {
        if ($rec->status !== 'draft') {
            throw new InventoryException('Rekonsiliasi ini sudah selesai. Buka kembali dulu untuk mengubah.');
        }
    }
}
