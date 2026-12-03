<?php

namespace App\Domain\Accounting;

use App\Domain\Support\CurrentBusiness;
use App\Domain\Support\Dec;
use App\Models\Account;
use App\Models\CashAccount;
use App\Models\PurchaseInvoice;
use App\Models\Sale;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Laporan keuangan dari jurnal (satu sumber kebenaran).
 */
class AccountingReports
{
    /** Mutasi debit/kredit per akun dalam rentang tanggal (null = sejak awal). */
    public function movements(?string $from, string $to): Collection
    {
        ChartOfAccounts::ensure(CurrentBusiness::id());

        return DB::table('journal_entry_lines')->where('business_id', CurrentBusiness::id())
            ->when($from, fn ($q) => $q->where('date', '>=', $from))->where('date', '<=', $to)
            ->groupBy('account_id')->selectRaw('account_id, SUM(debit) d, SUM(credit) c')->get()->keyBy('account_id');
    }

    public function accounts(): Collection
    {
        return Account::orderBy('code')->get();
    }

    /** Saldo bertanda sesuai saldo normal akun. */
    public function signed(Account $a, $row): string
    {
        $d = (string) ($row->d ?? 0);
        $c = (string) ($row->c ?? 0);

        return $a->normal_balance === 'debit' ? Dec::sub($d, $c, 2) : Dec::sub($c, $d, 2);
    }

    public function profitLoss(string $from, string $to): array
    {
        $mv = $this->movements($from, $to);
        $accounts = $this->accounts();
        $byCode = $accounts->keyBy('id');
        $parentCode = fn (Account $a) => $a->parent_id ? ($byCode[$a->parent_id]->code ?? '') : '';
        $section = function (callable $filter) use ($accounts, $mv) {
            $rows = $accounts->filter(fn ($a) => $a->is_postable && $filter($a))
                ->map(fn ($a) => ['id' => $a->id, 'code' => $a->code, 'name' => $a->name, 'amount' => $this->signed($a, $mv[$a->id] ?? null)])
                ->filter(fn ($r) => ! Dec::isZero($r['amount']))->values();

            return ['total' => Dec::sum($rows->pluck('amount')), 'accounts' => $rows];
        };

        $gross = $section(fn ($a) => $a->type === 'revenue');
        $discount = $section(fn ($a) => $a->type === 'contra_revenue' && $a->system_key !== 'sales_return');
        $returns = $section(fn ($a) => $a->system_key === 'sales_return');
        $netSales = Dec::sub(Dec::sub($gross['total'], $discount['total'], 2), $returns['total'], 2);
        $cogs = $section(fn ($a) => $a->type === 'cogs');
        $grossProfit = Dec::sub($netSales, $cogs['total'], 2);
        $opex = $section(fn ($a) => $a->type === 'expense' && str_starts_with($parentCode($a), '6'));
        $admin = $section(fn ($a) => $a->type === 'expense' && str_starts_with($parentCode($a), '7'));
        $otherExp = $section(fn ($a) => $a->type === 'expense' && ! str_starts_with($parentCode($a), '6') && ! str_starts_with($parentCode($a), '7'));
        $operating = Dec::sub(Dec::sub(Dec::sub($grossProfit, $opex['total'], 2), $admin['total'], 2), $otherExp['total'], 2);
        $nonOpIncome = $section(fn ($a) => $a->type === 'other_income');
        $nonOpExpense = $section(fn ($a) => $a->type === 'other_expense');
        $net = Dec::sub(Dec::add($operating, $nonOpIncome['total'], 2), $nonOpExpense['total'], 2);

        return [
            'gross_sales' => $gross, 'discounts' => $discount, 'returns' => $returns, 'net_sales' => $netSales, 'cogs' => $cogs, 'gross_profit' => $grossProfit,
            'operating_expenses' => $opex, 'admin_expenses' => $admin, 'other_expenses' => $otherExp, 'operating_profit' => $operating,
            'non_operating_income' => $nonOpIncome, 'non_operating_expense' => $nonOpExpense, 'net_profit' => $net,
            'total_expenses' => Dec::add(Dec::add(Dec::add($opex['total'], $admin['total'], 2), $otherExp['total'], 2), $nonOpExpense['total'], 2),
        ];
    }

    /** Ringkasan laba rugi dalam bahasa sederhana. */
    public function explain(array $pl, string $periodLabel): array
    {
        $fmt = fn ($v) => 'Rp'.number_format((float) $v, 0, ',', '.');
        $lines = [];
        if (Dec::isZero($pl['net_sales']) && Dec::isZero($pl['total_expenses'])) {
            return ["Belum ada transaksi yang tercatat pada {$periodLabel}."];
        }
        $lines[] = "Penjualan bersih {$periodLabel} sebesar {$fmt($pl['net_sales'])}".(Dec::isPositive(Dec::add($pl['discounts']['total'], $pl['returns']['total'], 2)) ? " (setelah diskon & retur {$fmt(Dec::add($pl['discounts']['total'], $pl['returns']['total'], 2))})." : '.');
        $lines[] = "Dari penjualan tersebut, {$fmt($pl['cogs']['total'])} adalah modal barang yang terjual (HPP), sehingga laba kotor {$fmt($pl['gross_profit'])}"
            .(Dec::isPositive($pl['net_sales']) ? ' ('.round((float) $pl['gross_profit'] / (float) $pl['net_sales'] * 100, 1).'% dari penjualan).' : '.');
        $lines[] = "Setelah dikurangi biaya operasional & lain-lain {$fmt($pl['total_expenses'])}"
            .(Dec::isPositive($pl['non_operating_income']['total']) ? " dan ditambah pendapatan lain {$fmt($pl['non_operating_income']['total'])}" : '')
            .', '.(Dec::isNegative($pl['net_profit']) ? "bisnis Anda rugi {$fmt(Dec::neg($pl['net_profit'], 2))}." : "keuntungan bersih Anda {$fmt($pl['net_profit'])}.");

        return $lines;
    }

    public function balanceSheet(string $asOf): array
    {
        $mv = $this->movements(null, $asOf);
        $accounts = $this->accounts();
        $group = function (string $type) use ($accounts, $mv) {
            $rows = $accounts->filter(fn ($a) => $a->is_postable && $a->type === $type)
                ->map(fn ($a) => ['id' => $a->id, 'code' => $a->code, 'name' => $a->name, 'amount' => $this->signed($a, $mv[$a->id] ?? null)])
                ->filter(fn ($r) => ! Dec::isZero($r['amount']))->values();

            return ['total' => Dec::sum($rows->pluck('amount')), 'accounts' => $rows];
        };
        $assets = $group('asset');
        $liabilities = $group('liability');
        $equity = $group('equity');
        // laba berjalan = seluruh akun laba-rugi sampai tanggal laporan (belum ditutup ke laba ditahan)
        $earnings = $this->profitLoss('1900-01-01', $asOf)['net_profit'];
        $totalEquity = Dec::add($equity['total'], $earnings, 2);

        return [
            'assets' => $assets, 'liabilities' => $liabilities, 'equity' => $equity, 'current_earnings' => $earnings, 'total_equity' => $totalEquity,
            'total_liabilities_equity' => Dec::add($liabilities['total'], $totalEquity, 2),
            'balanced' => Dec::cmp($assets['total'], Dec::add($liabilities['total'], $totalEquity, 2)) === 0,
        ];
    }

    public function trialBalance(string $from, string $to): array
    {
        $opening = $this->movements(null, Carbon::parse($from)->subDay()->toDateString());
        $period = $this->movements($from, $to);
        $rows = $this->accounts()->filter(fn ($a) => $a->is_postable)->map(function ($a) use ($opening, $period) {
            $o = $opening[$a->id] ?? null;
            $p = $period[$a->id] ?? null;
            $openNet = Dec::sub($o->d ?? 0, $o->c ?? 0, 2);
            $endNet = Dec::add($openNet, Dec::sub($p->d ?? 0, $p->c ?? 0, 2), 2);

            return ['id' => $a->id, 'code' => $a->code, 'name' => $a->name, 'type' => $a->type, 'opening' => $openNet, 'debit' => (string) ($p->d ?? '0'), 'credit' => (string) ($p->c ?? '0'), 'ending' => $endNet];
        })->filter(fn ($r) => ! Dec::isZero($r['opening']) || ! Dec::isZero($r['debit']) || ! Dec::isZero($r['credit']))->values();

        return ['rows' => $rows, 'total_debit' => Dec::sum($rows->pluck('debit')), 'total_credit' => Dec::sum($rows->pluck('credit')),
            'ending_debit' => Dec::sum($rows->pluck('ending')->filter(fn ($v) => Dec::isPositive($v))),
            'ending_credit' => Dec::neg(Dec::sum($rows->pluck('ending')->filter(fn ($v) => Dec::isNegative($v))), 2)];
    }

    public function ledger(Account $account, string $from, string $to): array
    {
        $o = $this->movements(null, Carbon::parse($from)->subDay()->toDateString())[$account->id] ?? null;
        $opening = $this->signed($account, $o);
        $lines = DB::table('journal_entry_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('l.account_id', $account->id)->whereBetween('l.date', [$from, $to])->orderBy('l.date')->orderBy('l.id')
            ->get(['l.id', 'l.date', 'l.debit', 'l.credit', 'l.memo', 'e.id as entry_id', 'e.number', 'e.description', 'e.reference_number', 'e.source']);
        $balance = $opening;
        $rows = $lines->map(function ($l) use (&$balance, $account) {
            $delta = $account->normal_balance === 'debit' ? Dec::sub($l->debit, $l->credit, 2) : Dec::sub($l->credit, $l->debit, 2);
            $balance = Dec::add($balance, $delta, 2);

            return (array) $l + ['balance' => $balance];
        });

        return ['opening' => $opening, 'rows' => $rows, 'closing' => $balance, 'debit' => Dec::sum($lines->pluck('debit')), 'credit' => Dec::sum($lines->pluck('credit'))];
    }

    /**
     * Arus kas dari mutasi kas/bank (bukan dari laba). Transfer antar kas tidak dihitung sebagai masuk/keluar.
     */
    public function cashflow(string $from, string $to, string $groupBy, ?int $cashAccountId = null): array
    {
        $base = DB::table('cash_transactions')->where('business_id', CurrentBusiness::id())->when($cashAccountId, fn ($q) => $q->where('cash_account_id', $cashAccountId));
        $opening = (string) (clone $base)->where('date', '<', $from.' 00:00:00')->selectRaw("COALESCE(SUM(CASE WHEN direction='in' THEN amount ELSE -amount END),0) s")->value('s');
        $tx = (clone $base)->whereBetween('date', [$from.' 00:00:00', $to.' 23:59:59'])
            ->when(! $cashAccountId, fn ($q) => $q->whereNotIn('type', ['transfer_in', 'transfer_out']))->get(['date', 'direction', 'type', 'amount']);

        $labels = ['down_payment' => 'Uang muka', 'asset_purchase' => 'Pembelian aset tetap', 'asset_sale' => 'Penjualan aset tetap', 'sale' => 'Penjualan tunai/non-tunai', 'receivable_payment' => 'Pelunasan piutang', 'other_income' => 'Pendapatan lain', 'opening' => 'Saldo awal / setoran modal',
            'pos_over' => 'Selisih kas lebih', 'purchase_refund' => 'Refund dari supplier', 'purchase_payment' => 'Pembayaran ke supplier', 'expense' => 'Biaya operasional',
            'sales_refund' => 'Refund ke pelanggan', 'pos_short' => 'Selisih kas kurang', 'reversal' => 'Pembatalan transaksi', 'transfer_in' => 'Transfer masuk', 'transfer_out' => 'Transfer keluar'];
        $byType = $tx->groupBy(fn ($t) => $t->direction.'|'.$t->type)->map(fn ($g, $k) => ['direction' => explode('|', $k)[0], 'type' => explode('|', $k)[1],
            'label' => $labels[explode('|', $k)[1]] ?? explode('|', $k)[1], 'amount' => Dec::sum($g->pluck('amount'))])->values()->sortBy('direction')->values();

        $key = fn ($d) => match ($groupBy) {
            'week' => Carbon::parse($d)->startOfWeek()->toDateString(),
            'month' => Carbon::parse($d)->format('Y-m'),
            default => Carbon::parse($d)->toDateString(),
        };
        $series = $tx->groupBy(fn ($t) => $key($t->date))->map(fn ($g, $k) => ['period' => $k,
            'in' => Dec::sum($g->where('direction', 'in')->pluck('amount')), 'out' => Dec::sum($g->where('direction', 'out')->pluck('amount'))])->sortKeys()->values();
        $in = Dec::sum($tx->where('direction', 'in')->pluck('amount'));
        $out = Dec::sum($tx->where('direction', 'out')->pluck('amount'));

        return ['opening' => Dec::round($opening, 2), 'in' => $in, 'out' => $out, 'closing' => Dec::add($opening, Dec::sub($in, $out, 2), 2), 'by_type' => $byType, 'series' => $series,
            'accounts' => CashAccount::orderBy('name')->get(['id', 'name', 'type', 'balance'])];
    }

    /** Umur piutang / hutang per pelanggan / supplier. */
    public function aging(string $kind, string $asOf): array
    {
        $rows = $kind === 'receivable'
            ? Sale::with('customer:id,name')->where('status', 'posted')->where('balance_due', '>', 0)->get(['id', 'number', 'date', 'due_date', 'balance_due', 'customer_id'])
                ->map(fn ($s) => ['id' => $s->id, 'number' => $s->number, 'party_id' => $s->customer_id, 'party' => $s->customer?->name ?? 'Umum', 'date' => $s->date, 'due_date' => $s->due_date ?? $s->date, 'amount' => (string) $s->balance_due])
            : PurchaseInvoice::with('supplier:id,name')->where('status', 'posted')->where('balance_due', '>', 0)->get(['id', 'number', 'date', 'due_date', 'balance_due', 'supplier_id'])
                ->map(fn ($s) => ['id' => $s->id, 'number' => $s->number, 'party_id' => $s->supplier_id, 'party' => $s->supplier?->name, 'date' => $s->date, 'due_date' => $s->due_date ?? $s->date, 'amount' => (string) $s->balance_due]);

        $asOfDate = Carbon::parse($asOf)->startOfDay();
        $bucket = function ($due) use ($asOfDate) {
            $days = (int) Carbon::parse($due)->startOfDay()->diffInDays($asOfDate, false);

            return $days <= 0 ? 'current' : ($days <= 30 ? 'd30' : ($days <= 60 ? 'd60' : ($days <= 90 ? 'd90' : 'over90')));
        };
        $rows = $rows->map(fn ($r) => $r + ['bucket' => $bucket($r['due_date']), 'days_overdue' => max(0, (int) Carbon::parse($r['due_date'])->startOfDay()->diffInDays($asOfDate, false))]);
        $parties = $rows->groupBy('party_id')->map(function ($g) {
            $sum = fn ($b) => Dec::sum($g->where('bucket', $b)->pluck('amount'));

            return ['party' => $g->first()['party'], 'current' => $sum('current'), 'd30' => $sum('d30'), 'd60' => $sum('d60'), 'd90' => $sum('d90'), 'over90' => $sum('over90'), 'total' => Dec::sum($g->pluck('amount')), 'count' => $g->count()];
        })->sortByDesc(fn ($p) => (float) $p['total'])->values();
        $totals = collect(['current', 'd30', 'd60', 'd90', 'over90', 'total'])->mapWithKeys(fn ($k) => [$k => Dec::sum($parties->pluck($k))]);

        return ['parties' => $parties, 'documents' => $rows->sortByDesc('days_overdue')->values()->take(200), 'totals' => $totals];
    }

    public function tax(string $from, string $to): array
    {
        $mv = $this->movements($from, $to);
        $acc = $this->accounts()->keyBy('system_key');
        $out = $this->signed($acc['vat_out'], $mv[$acc['vat_out']->id] ?? null);
        $in = $this->signed($acc['vat_in'], $mv[$acc['vat_in']->id] ?? null);

        return ['output' => $out, 'input' => $in, 'payable' => Dec::sub($out, $in, 2)];
    }
}
