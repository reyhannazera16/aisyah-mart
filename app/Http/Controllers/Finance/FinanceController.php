<?php

namespace App\Http\Controllers\Finance;

use App\Domain\Accounting\AccountingReports;
use App\Domain\Accounting\CashVoucherService;
use App\Domain\Accounting\ChartOfAccounts;
use App\Domain\Proofs\ProofService;
use App\Domain\Support\CurrentBusiness;
use App\Domain\Support\Tagging;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\CashAccount;
use App\Models\CashTransaction;
use App\Models\CashVoucher;
use App\Models\ExpenseCategory;
use App\Models\JournalEntry;
use App\Models\Supplier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Kas & bank: saldo, kartu kas, voucher (biaya, pendapatan lain, transfer, saldo awal), umur piutang & hutang.
 */
class FinanceController extends Controller
{
    public function __construct(private CashVoucherService $vouchers, private AccountingReports $reports) {}

    public function index(Request $request): Response
    {
        Gate::authorize('finance.view');
        ChartOfAccounts::ensure(CurrentBusiness::id());
        $from = now()->startOfMonth()->toDateString();
        $to = now()->toDateString();
        $cf = $this->reports->cashflow($from, $to, 'day');

        return Inertia::render('finance/index', [
            'accounts' => CashAccount::orderBy('type')->orderBy('name')->get(['id', 'code', 'name', 'type', 'balance', 'is_active']),
            'month' => ['in' => $cf['in'], 'out' => $cf['out'], 'series' => $cf['series'], 'by_type' => $cf['by_type']],
            'recent' => CashTransaction::with('account:id,name')->latest('id')->limit(12)->get()
                ->map(fn ($t) => ['id' => $t->id, 'date' => $t->date, 'account' => $t->account?->name, 'direction' => $t->direction, 'type' => $t->type, 'amount' => $t->amount, 'reference_number' => $t->reference_number, 'description' => $t->description]),
            'receivable' => $this->reports->aging('receivable', $to)['totals'],
            'payable' => $this->reports->aging('payable', $to)['totals'],
            'pending' => CashVoucher::where('status', 'pending')->count(),
            'options' => $this->options(),
            'can' => ['create' => $request->user()->can('finance.expense')],
        ]);
    }

    public function cashCard(Request $request, CashAccount $account): Response
    {
        Gate::authorize('finance.view');
        $f = array_merge(['from' => now()->startOfMonth()->toDateString(), 'to' => now()->toDateString()], array_filter($request->only(['from', 'to'])));
        $cf = $this->reports->cashflow($f['from'], $f['to'], 'day', $account->id);

        return Inertia::render('finance/cash-card', [
            'account' => $account->only(['id', 'code', 'name', 'type', 'balance', 'bank_name', 'account_number']),
            'opening' => $cf['opening'], 'in' => $cf['in'], 'out' => $cf['out'], 'closing' => $cf['closing'],
            'rows' => CashTransaction::with('creator:id,name')->where('cash_account_id', $account->id)->whereBetween('date', [$f['from'].' 00:00:00', $f['to'].' 23:59:59'])
                ->orderBy('date')->orderBy('id')->paginate(50)->withQueryString()
                ->through(fn ($t) => ['id' => $t->id, 'date' => $t->date, 'direction' => $t->direction, 'type' => $t->type, 'amount' => $t->amount, 'balance_after' => $t->balance_after,
                    'reference_number' => $t->reference_number, 'description' => $t->description, 'user' => $t->creator?->name, 'is_reversed' => $t->is_reversed]),
            'filters' => $f,
        ]);
    }

    public function vouchers(Request $request): Response
    {
        Gate::authorize('finance.view');
        $f = array_merge(['type' => '', 'status' => '', 'q' => '', 'from' => now()->startOfMonth()->toDateString(), 'to' => now()->toDateString()], array_filter($request->only(['type', 'status', 'q', 'from', 'to'])));
        $q = CashVoucher::with(['cashAccount:id,name', 'toCashAccount:id,name', 'category:id,name', 'account:id,code,name', 'creator:id,name'])
            ->whereBetween('date', [$f['from'], $f['to']])
            ->when($f['type'], fn ($w, $v) => $w->where('type', $v))->when($f['status'], fn ($w, $v) => $w->where('status', $v))
            ->when($f['q'], fn ($w, $v) => $w->where(fn ($s) => $s->where('number', 'like', "%{$v}%")->orWhere('description', 'like', "%{$v}%")));

        return Inertia::render('finance/vouchers', [
            'vouchers' => (clone $q)->latest('date')->latest('id')->paginate(25)->withQueryString()->through(fn (CashVoucher $v) => [
                'id' => $v->id, 'number' => $v->number, 'type' => $v->type, 'type_label' => CashVoucher::TYPES[$v->type], 'date' => $v->date, 'amount' => $v->amount,
                'description' => $v->description, 'status' => $v->status, 'status_label' => CashVoucher::STATUSES[$v->status],
                'account' => $v->type === 'transfer' ? "{$v->cashAccount?->name} → {$v->toCashAccount?->name}" : $v->cashAccount?->name,
                'category' => $v->category?->name ?? $v->account?->name, 'creator' => $v->creator?->name,
            ]),
            'summary' => collect(CashVoucher::TYPES)->map(fn ($l, $t) => (string) (clone $q)->where('type', $t)->where('status', 'posted')->sum('amount')),
            'filters' => $f,
            'options' => $this->options(),
            'can' => ['create' => $request->user()->can('finance.expense')],
        ]);
    }

    public function storeVoucher(Request $request): RedirectResponse
    {
        Gate::authorize('finance.expense');
        $bid = CurrentBusiness::id();
        $type = $request->input('type');
        $cash = Rule::exists('cash_accounts', 'id')->where('business_id', $bid)->whereNull('deleted_at');
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(CashVoucher::TYPES))],
            'date' => ['required', 'date', 'before_or_equal:'.now()->addDay()->toDateString()],
            'cash_account_id' => ['required', $cash],
            'to_cash_account_id' => [Rule::requiredIf($type === 'transfer'), 'nullable', 'different:cash_account_id', $cash],
            'expense_category_id' => [Rule::requiredIf($type === 'expense'), 'nullable', Rule::exists('expense_categories', 'id')->where('business_id', $bid)],
            'account_id' => ['nullable', Rule::exists('accounts', 'id')->where('business_id', $bid)->where('is_postable', true)->whereIn('type', ['revenue', 'other_income', 'equity', 'liability'])],
            'supplier_id' => ['nullable', Rule::exists('suppliers', 'id')->where('business_id', $bid)],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999999'],
            'description' => ['required', 'string', 'max:255'],
            'reference' => ['nullable', 'string', 'max:100'],
            'proof_ids' => ['nullable', 'array', 'max:10'],
            'proof_ids.*' => ['integer'],
            'attachments' => ['nullable', 'array', 'max:5'],
            'attachments.*' => ['file', 'max:5120', 'mimes:pdf,jpg,jpeg,png,webp', 'mimetypes:application/pdf,image/jpeg,image/png,image/webp'],
        ] + Tagging::rules(), [
            'expense_category_id.required' => 'Pilih kategori biaya.', 'to_cash_account_id.required' => 'Pilih akun tujuan.', 'to_cash_account_id.different' => 'Akun tujuan harus berbeda.',
            'description.required' => 'Keterangan wajib diisi.', 'amount.gt' => 'Nominal harus lebih dari 0.', 'attachments.*.mimes' => 'Bukti harus PDF atau gambar.',
        ]);
        $proofIds = $data['proof_ids'] ?? [];
        unset($data['proof_ids']);
        $proofs = app(ProofService::class);
        // saldo awal tidak butuh bukti; lampiran PDF juga diterima sebagai bukti
        if ($type !== 'opening' && ! $request->hasFile('attachments')) {
            $proofs->requireProofs('cash_voucher', $proofIds);
        }
        $v = $this->vouchers->create($data);
        $warnings = $proofs->attach($v, $proofIds, 'cash_voucher');
        foreach ($request->file('attachments', []) as $file) {
            $v->attachments()->create(['original_name' => mb_substr($file->getClientOriginalName(), 0, 191),
                'path' => $file->storeAs('attachments/'.$bid, Str::uuid().'.'.$file->extension(), 'local'), 'mime' => $file->getMimeType(), 'size' => $file->getSize(), 'uploaded_by' => $request->user()->id]);
        }

        return redirect()->route('finance.vouchers.show', $v)->with('success', $v->status === 'pending' ? "{$v->number} menunggu persetujuan atasan." : "{$v->number} tercatat. Saldo kas sudah diperbarui.")
            ->with('warning', $warnings ? implode(' ', $warnings) : null);
    }

    public function showVoucher(Request $request, CashVoucher $voucher): Response
    {
        Gate::authorize('finance.view');
        $voucher->load(['project:id,code,name', 'department:id,code,name', 'cashAccount:id,name', 'toCashAccount:id,name', 'category:id,name', 'account:id,code,name', 'supplier:id,name', 'creator:id,name', 'approver:id,name', 'attachments']);

        return Inertia::render('finance/voucher-show', [
            'voucher' => array_merge($voucher->toArray(), $voucher->taggingSummary(), ['type_label' => CashVoucher::TYPES[$voucher->type], 'status_label' => CashVoucher::STATUSES[$voucher->status],
                'attachments' => $voucher->attachments->map(fn ($a) => ['id' => $a->id, 'name' => $a->original_name, 'url' => route('attachments.show', $a)])]),
            'journals' => JournalEntry::with('lines.account:id,code,name')->where('reference_type', $voucher->getMorphClass())->where('reference_id', $voucher->id)->orderBy('id')->get(),
            'can' => [
                'approve' => $voucher->status === 'pending' && $request->user()->can('finance.expense_approve') && $voucher->created_by !== $request->user()->id,
                'void' => $voucher->status === 'posted' && $request->user()->can('finance.expense_approve'),
            ],
        ]);
    }

    public function voucherAction(Request $request, CashVoucher $voucher, string $action): RedirectResponse
    {
        Gate::authorize('finance.expense_approve');
        if ($action === 'approve') {
            $this->vouchers->approve($voucher);

            return back()->with('success', 'Disetujui dan diposting.');
        }
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']], ['reason.required' => 'Alasan wajib diisi.'])['reason'];
        $action === 'reject' ? $this->vouchers->reject($voucher, $reason) : $this->vouchers->void($voucher, $reason);

        return back()->with('success', $action === 'reject' ? 'Biaya ditolak.' : 'Voucher dibatalkan; kas & jurnal dibalik.');
    }

    public function aging(Request $request, string $kind): Response
    {
        Gate::authorize('finance.view');
        $asOf = $request->query('as_of', now()->toDateString());

        return Inertia::render('finance/aging', ['kind' => $kind, 'as_of' => $asOf, 'report' => $this->reports->aging($kind, $asOf)]);
    }

    private function options(): array
    {
        $opt = fn ($rows, $label = 'name') => $rows->map(fn ($r) => ['value' => (string) $r->id, 'label' => is_callable($label) ? $label($r) : $r->{$label}])->values();

        return [
            'types' => collect(CashVoucher::TYPES)->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
            'statuses' => collect(CashVoucher::STATUSES)->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
            'cash_accounts' => $opt(CashAccount::where('is_active', true)->orderBy('name')->get(['id', 'name', 'balance']), fn ($a) => $a->name.' · saldo Rp'.number_format((float) $a->balance, 0, ',', '.')),
            'categories' => $opt(ExpenseCategory::where('is_active', true)->orderBy('name')->get(['id', 'name'])),
            'income_accounts' => $opt(Account::where('is_postable', true)->whereIn('type', ['revenue', 'other_income', 'equity'])->orderBy('code')->get(['id', 'code', 'name']), fn ($a) => "{$a->code} · {$a->name}"),
            'suppliers' => $opt(Supplier::where('is_active', true)->orderBy('name')->get(['id', 'name'])),
            'tagging' => Tagging::options(),
        ];
    }
}
