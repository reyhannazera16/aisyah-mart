<?php

namespace App\Http\Controllers\Finance;

use App\Domain\Finance\BankReconciliationService;
use App\Domain\Support\CurrentBusiness;
use App\Domain\Support\Dec;
use App\Http\Controllers\Controller;
use App\Models\BankReconciliation;
use App\Models\CashAccount;
use App\Models\CashTransaction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Rekonsiliasi bank: cocokkan mutasi buku dengan rekening koran sampai selisih nol. */
class BankReconciliationController extends Controller
{
    public function __construct(private BankReconciliationService $service) {}

    public function index(Request $request): Response
    {
        Gate::authorize('finance.view');
        $accounts = CashAccount::where('is_active', true)->orderByRaw("type = 'bank' desc")->orderBy('name')->get(['id', 'name', 'type', 'balance']);

        return Inertia::render('finance/reconciliations', [
            'rows' => BankReconciliation::with(['cashAccount:id,name', 'creator:id,name', 'completer:id,name'])->latest('statement_date')->latest('id')->paginate(25)
                ->through(fn (BankReconciliation $r) => ['id' => $r->id, 'account' => $r->cashAccount?->name, 'statement_date' => $r->statement_date,
                    'statement_balance' => $r->statement_balance, 'cleared_balance' => $r->status === 'draft' ? $this->service->clearedBalance($r) : $r->cleared_balance,
                    'status' => $r->status, 'status_label' => BankReconciliation::STATUSES[$r->status], 'by' => ($r->completer ?? $r->creator)?->name, 'completed_at' => $r->completed_at]),
            'accounts' => $accounts->map(function ($a) {
                $last = BankReconciliation::where('cash_account_id', $a->id)->where('status', 'completed')->latest('statement_date')->first(['statement_date', 'statement_balance']);
                $open = CashTransaction::where('cash_account_id', $a->id)->whereNull('reconciled_at')->count();

                return ['value' => (string) $a->id, 'label' => $a->name, 'type' => $a->type, 'balance' => $a->balance, 'last_date' => $last?->statement_date,
                    'last_balance' => $last?->statement_balance, 'unreconciled' => $open];
            }),
            'can' => ['manage' => $request->user()->can('finance.payment')],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('finance.payment');
        $data = $request->validate([
            'cash_account_id' => ['required', Rule::exists('cash_accounts', 'id')->where('business_id', CurrentBusiness::id())],
            'statement_date' => ['required', 'date', 'before_or_equal:today'],
            'statement_balance' => ['required', 'numeric', 'between:-999999999999,999999999999'],
            'notes' => ['nullable', 'string', 'max:255'],
        ], ['statement_balance.required' => 'Isi saldo akhir di rekening koran.']);
        $rec = $this->service->start($data);

        return redirect()->route('reconciliations.show', $rec);
    }

    public function show(Request $request, BankReconciliation $reconciliation): Response
    {
        Gate::authorize('finance.view');
        $r = $reconciliation->load(['cashAccount:id,name,bank_name,account_number,balance', 'creator:id,name', 'completer:id,name']);
        $rows = $r->status === 'draft'
            ? $this->service->candidates($r)->orderBy('date')->orderBy('id')->limit(2000)->get()
            : CashTransaction::where('bank_reconciliation_id', $r->id)->orderBy('date')->orderBy('id')->get();
        $cleared = $r->status === 'draft' ? $this->service->clearedBalance($r) : (string) $r->cleared_balance;
        $bookAtDate = (string) CashTransaction::where('cash_account_id', $r->cash_account_id)->where('date', '<=', $r->statement_date->toDateString().' 23:59:59')
            ->selectRaw("COALESCE(SUM(CASE WHEN direction = 'in' THEN amount ELSE -amount END), 0) as s")->value('s');

        return Inertia::render('finance/reconciliation-show', [
            'rec' => ['id' => $r->id, 'account' => $r->cashAccount?->only(['id', 'name', 'bank_name', 'account_number']), 'statement_date' => $r->statement_date,
                'statement_balance' => $r->statement_balance, 'opening_balance' => $r->opening_balance, 'cleared_balance' => $cleared,
                'difference' => Dec::sub($r->statement_balance, $cleared, 2), 'book_balance' => Dec::round($bookAtDate, 2), 'status' => $r->status,
                'status_label' => BankReconciliation::STATUSES[$r->status], 'notes' => $r->notes, 'creator' => $r->creator?->name, 'completer' => $r->completer?->name,
                'completed_at' => $r->completed_at],
            'transactions' => $rows->map(fn (CashTransaction $t) => ['id' => $t->id, 'date' => $t->date, 'direction' => $t->direction, 'type' => $t->type, 'amount' => $t->amount,
                'reference_number' => $t->reference_number, 'description' => $t->description, 'checked' => (int) $t->bank_reconciliation_id === $r->id]),
            'can' => [
                'edit' => $r->status === 'draft' && $request->user()->can('finance.payment'),
                'reopen' => $r->status === 'completed' && $request->user()->can('finance.payment')
                    && BankReconciliation::where('cash_account_id', $r->cash_account_id)->where('status', 'completed')->latest('statement_date')->value('id') === $r->id,
            ],
        ]);
    }

    public function update(Request $request, BankReconciliation $reconciliation): RedirectResponse
    {
        Gate::authorize('finance.payment');
        $data = $request->validate(['ids' => ['present', 'array'], 'ids.*' => ['integer']]);
        $this->service->select($reconciliation, $data['ids']);

        return back();
    }

    public function adjust(Request $request, BankReconciliation $reconciliation): RedirectResponse
    {
        Gate::authorize('finance.expense');
        $d = $request->validate(['kind' => ['required', 'in:fee,interest'], 'amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'date' => ['required', 'date', 'before_or_equal:'.$reconciliation->statement_date->toDateString()], 'description' => ['nullable', 'string', 'max:255']],
            ['date.before_or_equal' => 'Tanggal tidak boleh setelah tanggal rekening koran.']);
        $v = $this->service->adjust($reconciliation, $d['kind'], (string) $d['amount'], $d['date'], $d['description'] ?? null);

        return back()->with('success', "{$v->number} dicatat dan dicentang.");
    }

    public function complete(BankReconciliation $reconciliation): RedirectResponse
    {
        Gate::authorize('finance.payment');
        $this->service->complete($reconciliation);

        return back()->with('success', 'Rekonsiliasi selesai: saldo buku cocok dengan rekening koran.');
    }

    public function reopen(BankReconciliation $reconciliation): RedirectResponse
    {
        Gate::authorize('finance.payment');
        $this->service->reopen($reconciliation);

        return back()->with('success', 'Rekonsiliasi dibuka kembali.');
    }

    public function destroy(BankReconciliation $reconciliation): RedirectResponse
    {
        Gate::authorize('finance.payment');
        $this->service->delete($reconciliation);

        return redirect()->route('reconciliations.index')->with('success', 'Draft rekonsiliasi dihapus.');
    }
}
