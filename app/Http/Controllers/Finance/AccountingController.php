<?php

namespace App\Http\Controllers\Finance;

use App\Domain\Accounting\AccountingReports;
use App\Domain\Accounting\ChartOfAccounts;
use App\Domain\Accounting\JournalService;
use App\Domain\Audit\AuditLogger;
use App\Domain\Support\CurrentBusiness;
use App\Domain\Support\Dec;
use App\Domain\Support\Tagging;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\JournalEntry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Bagan akun, jurnal, dan laporan keuangan (laba rugi, neraca, neraca saldo, buku besar, arus kas, PPN), tutup buku.
 */
class AccountingController extends Controller
{
    public function __construct(private AccountingReports $reports, private JournalService $journal) {}

    private function period(Request $request, string $default = 'month'): array
    {
        $from = $request->query('from') ?: ($default === 'month' ? now()->startOfMonth()->toDateString() : now()->startOfYear()->toDateString());
        $to = $request->query('to') ?: now()->toDateString();

        return [Carbon::parse($from)->toDateString(), Carbon::parse($to)->toDateString()];
    }

    // -------- Bagan akun --------
    public function accounts(Request $request): Response
    {
        Gate::authorize('finance.view');
        ChartOfAccounts::ensure(CurrentBusiness::id());
        $mv = $this->reports->movements(null, now()->toDateString());

        return Inertia::render('accounting/accounts', [
            'accounts' => Account::orderBy('code')->get()->map(fn ($a) => array_merge($a->only(['id', 'code', 'name', 'type', 'normal_balance', 'parent_id', 'system_key', 'is_postable', 'is_active']),
                ['balance' => $this->reports->signed($a, $mv[$a->id] ?? null), 'type_label' => Account::TYPES[$a->type]])),
            'types' => collect(Account::TYPES)->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
            'can' => ['manage' => $request->user()->can('finance.journal')],
        ]);
    }

    public function saveAccount(Request $request, ?Account $account = null): RedirectResponse
    {
        Gate::authorize('finance.journal');
        $bid = CurrentBusiness::id();
        $data = $request->validate([
            'code' => ['required', 'string', 'max:20', 'regex:/^[0-9.\-]+$/', Rule::unique('accounts', 'code')->where('business_id', $bid)->ignore($account?->id)],
            'name' => ['required', 'string', 'max:150'],
            'type' => [$account ? 'prohibited' : 'required', Rule::in(array_keys(Account::TYPES))],
            'parent_id' => ['nullable', Rule::exists('accounts', 'id')->where('business_id', $bid)],
            'is_active' => ['boolean'],
        ], ['code.unique' => 'Kode akun sudah dipakai.', 'code.regex' => 'Kode akun hanya angka, titik, atau strip.', 'type.prohibited' => 'Jenis akun tidak dapat diubah setelah dibuat.']);
        if ($account) {
            $account->update(collect($data)->only(['code', 'name', 'parent_id', 'is_active'])->all());
        } else {
            $debit = in_array($data['type'], ['asset', 'contra_revenue', 'cogs', 'expense', 'other_expense'], true);
            Account::create($data + ['normal_balance' => $debit ? 'debit' : 'credit', 'is_postable' => true]);
        }

        return back()->with('success', 'Akun disimpan.');
    }

    // -------- Jurnal --------
    public function journals(Request $request): Response
    {
        Gate::authorize('report.financial');
        [$from, $to] = $this->period($request);
        $f = ['from' => $from, 'to' => $to, 'source' => (string) $request->query('source', ''), 'q' => (string) $request->query('q', ''),
            'project' => (string) $request->query('project', ''), 'department' => (string) $request->query('department', '')];

        return Inertia::render('accounting/journals', [
            'journals' => JournalEntry::with(['lines.account:id,code,name', 'creator:id,name', 'project:id,code,name', 'department:id,name'])->whereBetween('date', [$from, $to])
                ->when($f['source'], fn ($q, $v) => $q->where('source', $v))
                ->when($f['project'], fn ($q, $v) => $q->where('project_id', $v))->when($f['department'], fn ($q, $v) => $q->where('department_id', $v))
                ->when($f['q'], fn ($q, $v) => $q->where(fn ($s) => $s->where('number', 'like', "%{$v}%")->orWhere('reference_number', 'like', "%{$v}%")->orWhere('description', 'like', "%{$v}%")))
                ->latest('date')->latest('id')->paginate(25)->withQueryString(),
            'filters' => $f,
            'sources' => collect(JournalEntry::SOURCES)->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
            'accounts' => Account::where('is_postable', true)->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name'])->map(fn ($a) => ['value' => (string) $a->id, 'label' => "{$a->code} · {$a->name}"]),
            'tagging' => Tagging::options(),
            'can' => ['manual' => $request->user()->can('finance.journal')],
        ]);
    }

    public function storeJournal(Request $request): RedirectResponse
    {
        Gate::authorize('finance.journal');
        $bid = CurrentBusiness::id();
        $data = $request->validate([
            'date' => ['required', 'date'],
            'description' => ['required', 'string', 'max:255'],
            'lines' => ['required', 'array', 'min:2', 'max:50'],
            'lines.*.account_id' => ['required', Rule::exists('accounts', 'id')->where('business_id', $bid)->where('is_postable', true)],
            'lines.*.debit' => ['nullable', 'numeric', 'min:0'],
            'lines.*.credit' => ['nullable', 'numeric', 'min:0'],
            'lines.*.memo' => ['nullable', 'string', 'max:255'],
        ] + Tagging::rules(), ['lines.min' => 'Jurnal minimal 2 baris.']);
        $d = Dec::sum(array_map(fn ($l) => $l['debit'] ?? 0, $data['lines']));
        $c = Dec::sum(array_map(fn ($l) => $l['credit'] ?? 0, $data['lines']));
        if (Dec::cmp($d, $c) !== 0 || ! Dec::isPositive($d)) {
            return back()->withErrors(['lines' => "Total debit ({$d}) harus sama dengan total kredit ({$c}) dan lebih dari 0."]);
        }
        $entry = DB::transaction(fn () => $this->journal->post($data['date'], $data['description'], 'manual',
            array_map(fn ($l) => [(int) $l['account_id'], $l['debit'] ?? 0, $l['credit'] ?? 0, $l['memo'] ?? null], $data['lines']), tagging: Tagging::extract($data)));
        AuditLogger::log('posted', $entry, "Jurnal umum {$entry->number}", null, ['total' => $entry->total]);

        return back()->with('success', "Jurnal {$entry->number} diposting.");
    }

    public function reverseJournal(Request $request, JournalEntry $journal): RedirectResponse
    {
        Gate::authorize('finance.journal');
        abort_unless($journal->source === 'manual', 403, 'Jurnal otomatis dibatalkan lewat dokumen sumbernya.');
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']])['reason'];
        DB::transaction(fn () => $this->journal->reverse($journal->load('lines'), $reason));
        AuditLogger::log('voided', $journal, "Jurnal {$journal->number} dibalik", null, null, $reason);

        return back()->with('success', 'Jurnal pembalik dibuat.');
    }

    // -------- Laporan --------
    public function profitLoss(Request $request): Response
    {
        Gate::authorize('report.financial');
        [$from, $to] = $this->period($request);
        $days = Carbon::parse($from)->diffInDays(Carbon::parse($to)) + 1;
        $prevTo = Carbon::parse($from)->subDay();
        $prevFrom = $prevTo->copy()->subDays($days - 1);
        $pl = $this->reports->profitLoss($from, $to);
        $label = Carbon::parse($from)->translatedFormat('j M Y').' – '.Carbon::parse($to)->translatedFormat('j M Y');

        return Inertia::render('accounting/profit-loss', [
            'report' => $pl,
            'previous' => $this->reports->profitLoss($prevFrom->toDateString(), $prevTo->toDateString()),
            'explanation' => $this->reports->explain($pl, 'periode ini'),
            'filters' => ['from' => $from, 'to' => $to], 'period_label' => $label,
            'previous_label' => $prevFrom->translatedFormat('j M').' – '.$prevTo->translatedFormat('j M Y'),
        ]);
    }

    public function balanceSheet(Request $request): Response
    {
        Gate::authorize('report.financial');
        $asOf = Carbon::parse($request->query('as_of', now()->toDateString()))->toDateString();

        return Inertia::render('accounting/balance-sheet', ['report' => $this->reports->balanceSheet($asOf), 'as_of' => $asOf]);
    }

    public function trialBalance(Request $request): Response
    {
        Gate::authorize('report.financial');
        [$from, $to] = $this->period($request);

        return Inertia::render('accounting/trial-balance', ['report' => $this->reports->trialBalance($from, $to), 'filters' => ['from' => $from, 'to' => $to]]);
    }

    public function ledger(Request $request): Response
    {
        Gate::authorize('report.financial');
        [$from, $to] = $this->period($request);
        $account = $request->integer('account_id') ? Account::find($request->integer('account_id')) : Account::where('system_key', 'cash_group')->first()?->children()->first();

        return Inertia::render('accounting/ledger', [
            'account' => $account?->only(['id', 'code', 'name', 'normal_balance']),
            'report' => $account ? $this->reports->ledger($account, $from, $to) : null,
            'accounts' => Account::where('is_postable', true)->orderBy('code')->get(['id', 'code', 'name'])->map(fn ($a) => ['value' => (string) $a->id, 'label' => "{$a->code} · {$a->name}"]),
            'filters' => ['from' => $from, 'to' => $to, 'account_id' => (string) ($account?->id ?? '')],
        ]);
    }

    public function cashflow(Request $request): Response
    {
        Gate::authorize('report.financial');
        [$from, $to] = $this->period($request);
        $group = in_array($request->query('group'), ['day', 'week', 'month'], true) ? $request->query('group') : 'day';

        return Inertia::render('accounting/cashflow', ['report' => $this->reports->cashflow($from, $to, $group, $request->integer('cash_account_id') ?: null),
            'filters' => ['from' => $from, 'to' => $to, 'group' => $group, 'cash_account_id' => (string) $request->query('cash_account_id', '')]]);
    }

    public function tax(Request $request): Response
    {
        Gate::authorize('report.financial');
        [$from, $to] = $this->period($request);
        $vat = fn (string $key) => DB::table('journal_entry_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')->where('a.system_key', $key)->where('a.business_id', CurrentBusiness::id())
            ->whereBetween('l.date', [$from, $to])->orderBy('l.date')->get(['l.date', 'l.debit', 'l.credit', 'e.number', 'e.reference_number', 'e.description']);

        return Inertia::render('accounting/tax', ['summary' => $this->reports->tax($from, $to), 'output' => $vat('vat_out'), 'input' => $vat('vat_in'), 'filters' => ['from' => $from, 'to' => $to]]);
    }

    // -------- Tutup buku --------
    public function closing(Request $request): Response
    {
        Gate::authorize('finance.view');
        $b = CurrentBusiness::get();

        return Inertia::render('accounting/closing', [
            'locked_until' => $b->locked_until?->toDateString(),
            'can' => ['close' => $request->user()->can('finance.close_period'), 'reopen' => $request->user()->isSuperAdmin()],
        ]);
    }

    public function close(Request $request): RedirectResponse
    {
        Gate::authorize('finance.close_period');
        $data = $request->validate(['locked_until' => ['required', 'date', 'before_or_equal:today'], 'password' => ['required', 'current_password'], 'reason' => ['nullable', 'string', 'max:255']],
            ['password.current_password' => 'Password salah.', 'locked_until.before_or_equal' => 'Tidak bisa menutup periode yang belum terjadi.']);
        $b = CurrentBusiness::get();
        $new = Carbon::parse($data['locked_until'])->toDateString();
        if ($b->locked_until && $new < $b->locked_until->toDateString() && ! $request->user()->isSuperAdmin()) {
            abort(403, 'Hanya Super Administrator yang dapat membuka kembali periode yang sudah ditutup.');
        }
        $old = $b->locked_until?->toDateString();
        $b->forceFill(['locked_until' => $new])->saveQuietly();
        AuditLogger::log('settings_changed', $b, 'Tutup buku sampai '.Carbon::parse($new)->format('d/m/Y'), ['locked_until' => $old], ['locked_until' => $new], $data['reason'] ?? null);

        return back()->with('success', 'Periode sampai '.Carbon::parse($new)->translatedFormat('j F Y').' dikunci. Transaksi baru tidak bisa diberi tanggal di periode tersebut.');
    }
}
