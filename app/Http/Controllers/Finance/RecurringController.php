<?php

namespace App\Http\Controllers\Finance;

use App\Domain\Finance\RecurringService;
use App\Domain\Support\CurrentBusiness;
use App\Domain\Support\Tagging;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\CashAccount;
use App\Models\CashVoucher;
use App\Models\ExpenseCategory;
use App\Models\RecurringTransaction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Transaksi berulang: biaya/pendapatan/transfer rutin atau jurnal rutin yang dibuat otomatis. */
class RecurringController extends Controller
{
    public function __construct(private RecurringService $service) {}

    public function index(Request $request): Response
    {
        Gate::authorize('finance.view');
        $u = $request->user();
        $accounts = CashAccount::withTrashed()->pluck('name', 'id');

        return Inertia::render('finance/recurring', [
            'rows' => RecurringTransaction::with(['runs' => fn ($q) => $q->limit(5), 'creator:id,name'])->orderByDesc('is_active')->orderBy('next_run')->get()
                ->map(function (RecurringTransaction $r) use ($accounts) {
                    $t = $r->template;
                    $amount = $r->kind === 'voucher' ? $t['amount'] : collect($t['lines'])->sum(fn ($l) => (float) $l['debit']);

                    return ['id' => $r->id, 'name' => $r->name, 'kind' => $r->kind, 'kind_label' => RecurringTransaction::KINDS[$r->kind],
                        'type_label' => $r->kind === 'voucher' ? CashVoucher::TYPES[$t['type']] ?? $t['type'] : 'Jurnal umum',
                        'account' => $r->kind === 'voucher' ? ($accounts[$t['cash_account_id']] ?? null) : null,
                        'amount' => (string) $amount, 'frequency' => $r->frequency, 'interval' => $r->interval,
                        'schedule' => ($r->interval > 1 ? "Tiap {$r->interval} " : '').RecurringTransaction::FREQUENCIES[$r->frequency],
                        'start_date' => $r->start_date, 'end_date' => $r->end_date, 'max_runs' => $r->max_runs, 'next_run' => $r->next_run,
                        'run_count' => $r->run_count, 'is_active' => $r->is_active, 'last_error' => $r->last_error, 'template' => $t,
                        'upcoming' => $r->is_active ? $this->service->preview($r) : [], 'creator' => $r->creator?->name,
                        'runs' => $r->runs->map(fn ($x) => ['id' => $x->id, 'date' => $x->scheduled_for, 'status' => $x->status, 'number' => $x->document_number,
                            'url' => $x->status === 'success' ? ($x->document_type === (new CashVoucher)->getMorphClass() ? "/finance/vouchers/{$x->document_id}" : '/accounting/journals?q='.$x->document_number) : null,
                            'message' => $x->message, 'at' => $x->created_at])];
                }),
            'options' => [
                'frequencies' => collect(RecurringTransaction::FREQUENCIES)->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
                'voucher_types' => collect(CashVoucher::TYPES)->except('opening')->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
                'cash_accounts' => CashAccount::where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($a) => ['value' => (string) $a->id, 'label' => $a->name]),
                'categories' => ExpenseCategory::where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($a) => ['value' => (string) $a->id, 'label' => $a->name]),
                'income_accounts' => Account::where('is_postable', true)->whereIn('type', ['revenue', 'other_income', 'equity'])->orderBy('code')->get(['id', 'code', 'name'])
                    ->map(fn ($a) => ['value' => (string) $a->id, 'label' => "{$a->code} · {$a->name}"]),
                'accounts' => Account::where('is_postable', true)->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name'])
                    ->map(fn ($a) => ['value' => (string) $a->id, 'label' => "{$a->code} · {$a->name}"]),
                'tagging' => Tagging::options(),
            ],
            'can' => ['voucher' => $u->can('finance.expense'), 'journal' => $u->can('finance.journal')],
        ]);
    }

    public function store(Request $request, ?RecurringTransaction $recurring = null): RedirectResponse
    {
        $kind = $recurring?->kind ?? $request->input('kind');
        Gate::authorize($kind === 'journal' ? 'finance.journal' : 'finance.expense');
        $bid = CurrentBusiness::id();
        $type = $request->input('template.type');
        $cash = Rule::exists('cash_accounts', 'id')->where('business_id', $bid)->whereNull('deleted_at');
        $rules = [
            'name' => ['required', 'string', 'max:191'],
            'kind' => ['required', Rule::in(array_keys(RecurringTransaction::KINDS))],
            'frequency' => ['required', Rule::in(array_keys(RecurringTransaction::FREQUENCIES))],
            'interval' => ['required', 'integer', 'min:1', 'max:24'],
            'start_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'max_runs' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'is_active' => ['boolean'],
            'template' => ['required', 'array'],
            'template.description' => [$kind === 'voucher' ? 'required' : 'nullable', 'string', 'max:255'],
        ];
        $tag = collect(Tagging::rules())->mapWithKeys(fn ($r, $k) => ["template.{$k}" => $r])->all();
        $rules += $kind === 'journal' ? [
            'template.lines' => ['required', 'array', 'min:2', 'max:50'],
            'template.lines.*.account_id' => ['required', Rule::exists('accounts', 'id')->where('business_id', $bid)->where('is_postable', true)],
            'template.lines.*.debit' => ['nullable', 'numeric', 'min:0'],
            'template.lines.*.credit' => ['nullable', 'numeric', 'min:0'],
            'template.lines.*.memo' => ['nullable', 'string', 'max:255'],
        ] : [
            'template.type' => ['required', Rule::in(['expense', 'income', 'transfer'])],
            'template.cash_account_id' => ['required', $cash],
            'template.to_cash_account_id' => [Rule::requiredIf($type === 'transfer'), 'nullable', 'different:template.cash_account_id', $cash],
            'template.expense_category_id' => [Rule::requiredIf($type === 'expense'), 'nullable', Rule::exists('expense_categories', 'id')->where('business_id', $bid)],
            'template.account_id' => ['nullable', Rule::exists('accounts', 'id')->where('business_id', $bid)->where('is_postable', true)],
            'template.amount' => ['required', 'numeric', 'gt:0', 'max:999999999999'],
            'template.reference' => ['nullable', 'string', 'max:100'],
        ];
        $data = $request->validate($rules + $tag, [
            'template.expense_category_id.required' => 'Pilih kategori biaya.', 'template.to_cash_account_id.required' => 'Pilih akun tujuan.',
            'template.description.required' => 'Keterangan wajib diisi.', 'template.amount.required' => 'Isi nominal.', 'template.lines.min' => 'Jurnal minimal 2 baris.',
        ]);
        $rec = $this->service->save($data, $recurring);

        return back()->with('success', "\"{$rec->name}\" disimpan. Berikutnya dibuat tanggal ".$rec->next_run->translatedFormat('d M Y').'.');
    }

    public function toggle(RecurringTransaction $recurring): RedirectResponse
    {
        Gate::authorize($recurring->kind === 'journal' ? 'finance.journal' : 'finance.expense');
        $recurring->update(['is_active' => ! $recurring->is_active]);

        return back()->with('success', $recurring->is_active ? 'Jadwal diaktifkan kembali.' : 'Jadwal dihentikan sementara.');
    }

    public function run(RecurringTransaction $recurring): RedirectResponse
    {
        Gate::authorize($recurring->kind === 'journal' ? 'finance.journal' : 'finance.expense');
        $run = $this->service->runNow($recurring);

        return back()->with('success', "{$run->document_number} dibuat untuk tanggal ".$run->scheduled_for->translatedFormat('d M Y').'.');
    }

    public function destroy(RecurringTransaction $recurring): RedirectResponse
    {
        Gate::authorize($recurring->kind === 'journal' ? 'finance.journal' : 'finance.expense');
        if ($recurring->run_count > 0) {
            $recurring->update(['is_active' => false]);

            return back()->with('success', 'Jadwal sudah pernah dijalankan, jadi dihentikan (riwayat tetap tersimpan).');
        }
        $recurring->delete();

        return back()->with('success', 'Jadwal dihapus.');
    }
}
