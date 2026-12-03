<?php

namespace App\Http\Controllers\Finance;

use App\Domain\Finance\GiroService;
use App\Domain\Proofs\ProofService;
use App\Domain\Support\CurrentBusiness;
use App\Http\Controllers\Controller;
use App\Models\CashAccount;
use App\Models\Customer;
use App\Models\Giro;
use App\Models\PurchaseInvoice;
use App\Models\Sale;
use App\Models\Supplier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Cek/giro masuk (dari pelanggan) & keluar (ke supplier): catat, cairkan, tolak, batal. */
class GiroController extends Controller
{
    public function __construct(private GiroService $service) {}

    public function index(Request $request): Response
    {
        Gate::authorize('finance.view');
        $f = array_merge(['direction' => 'in', 'status' => 'pending', 'q' => ''], $request->only(['direction', 'status', 'q']));
        $f['direction'] = $f['direction'] === 'out' ? 'out' : 'in';
        $soon = now()->addDays(3)->toDateString();

        return Inertia::render('finance/giros', [
            'rows' => Giro::with(['customer:id,name', 'supplier:id,name', 'invoice', 'cashAccount:id,name'])->where('direction', $f['direction'])
                ->when($f['status'], fn ($w, $v) => $w->where('status', $v))
                ->when($f['q'], fn ($w, $q) => $w->where(fn ($s) => $s->where('number', 'like', "%{$q}%")->orWhere('giro_number', 'like', "%{$q}%")
                    ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$q}%"))->orWhereHas('supplier', fn ($c) => $c->where('name', 'like', "%{$q}%"))))
                ->orderByRaw("status = 'pending' desc")->orderBy('due_date')->latest('id')->paginate(25)->withQueryString()
                ->through(fn (Giro $g) => ['id' => $g->id, 'number' => $g->number, 'instrument' => Giro::INSTRUMENTS[$g->instrument] ?? $g->instrument,
                    'giro_number' => $g->giro_number, 'bank_name' => $g->bank_name, 'party' => $g->partyName(), 'date' => $g->date, 'due_date' => $g->due_date,
                    'amount' => $g->amount, 'status' => $g->status, 'status_label' => Giro::STATUSES[$g->status], 'settled_date' => $g->settled_date,
                    'status_reason' => $g->status_reason, 'cash_account' => $g->cashAccount?->name, 'cash_account_id' => $g->cash_account_id ? (string) $g->cash_account_id : '',
                    'invoice' => $g->invoice ? ['number' => $g->invoice->number, 'url' => $g->invoice instanceof Sale ? "/sales/{$g->invoice_id}" : "/purchases/invoices/{$g->invoice_id}"] : null,
                    'due' => $g->status === 'pending' && $g->due_date->toDateString() <= $soon]),
            'filters' => $f,
            'summary' => collect(['in', 'out'])->mapWithKeys(fn ($d) => [$d => [
                'pending' => (string) Giro::where('direction', $d)->where('status', 'pending')->sum('amount'),
                'count' => Giro::where('direction', $d)->where('status', 'pending')->count(),
                'due' => Giro::where('direction', $d)->where('status', 'pending')->whereDate('due_date', '<=', $soon)->count(),
            ]]),
            'options' => [
                'customers' => Customer::where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($r) => ['value' => (string) $r->id, 'label' => $r->name]),
                'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($r) => ['value' => (string) $r->id, 'label' => $r->name]),
                'cash_accounts' => CashAccount::where('is_active', true)->orderByRaw("type = 'bank' desc")->orderBy('name')->get(['id', 'name'])->map(fn ($r) => ['value' => (string) $r->id, 'label' => $r->name]),
                'statuses' => collect(Giro::STATUSES)->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
                'instruments' => collect(Giro::INSTRUMENTS)->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
            ],
            'proof_required' => ProofService::required('giro'),
            'can' => ['manage' => $request->user()->can('finance.payment')],
        ]);
    }

    /** Faktur terbuka milik pelanggan/supplier untuk dipilih saat mencatat giro. */
    public function invoices(Request $request): JsonResponse
    {
        Gate::authorize('finance.view');
        $party = (int) $request->query('party');
        $rows = $request->query('direction') === 'out'
            ? PurchaseInvoice::where('supplier_id', $party)->where('status', 'posted')->where('balance_due', '>', 0)->orderBy('date')->get(['id', 'number', 'date', 'due_date', 'balance_due'])
            : Sale::where('customer_id', $party)->where('status', 'posted')->where('balance_due', '>', 0)->orderBy('date')->get(['id', 'number', 'date', 'due_date', 'balance_due']);

        return response()->json($rows->map(fn ($r) => ['id' => $r->id, 'number' => $r->number, 'date' => $r->date, 'due_date' => $r->due_date, 'balance_due' => $r->balance_due]));
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('finance.payment');
        $bid = CurrentBusiness::id();
        $in = $request->input('direction') !== 'out';
        $data = $request->validate([
            'direction' => ['required', 'in:in,out'],
            'instrument' => ['required', Rule::in(array_keys(Giro::INSTRUMENTS))],
            'customer_id' => [Rule::requiredIf($in), 'nullable', Rule::exists('customers', 'id')->where('business_id', $bid)],
            'supplier_id' => [Rule::requiredIf(! $in), 'nullable', Rule::exists('suppliers', 'id')->where('business_id', $bid)],
            'invoice_id' => ['required', 'integer'],
            'giro_number' => ['required', 'string', 'max:60'],
            'bank_name' => ['nullable', 'string', 'max:100'],
            'date' => ['required', 'date', 'before_or_equal:'.now()->addDay()->toDateString()],
            'due_date' => ['required', 'date', 'after_or_equal:date'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999999'],
            'cash_account_id' => ['nullable', Rule::exists('cash_accounts', 'id')->where('business_id', $bid)],
            'notes' => ['nullable', 'string', 'max:255'],
            'proof_ids' => ['nullable', 'array', 'max:10'], 'proof_ids.*' => ['integer'],
        ], ['customer_id.required' => 'Pilih pelanggan.', 'supplier_id.required' => 'Pilih supplier.', 'invoice_id.required' => 'Pilih faktur yang dibayar.',
            'giro_number.required' => 'Isi nomor cek/giro.', 'due_date.after_or_equal' => 'Tanggal jatuh tempo tidak boleh sebelum tanggal terima.']);
        $proofIds = $data['proof_ids'] ?? [];
        unset($data['proof_ids']);
        $proofs = app(ProofService::class);
        $proofs->requireProofs('giro', $proofIds);
        $g = $this->service->create($data);
        $warnings = $proofs->attach($g, $proofIds, 'giro');

        return redirect("/finance/giros?direction={$g->direction}")->with('success', "Giro {$g->number} dicatat; sisa tagihan {$g->invoice->number} berkurang.")
            ->with('warning', $warnings ? implode(' ', $warnings) : null);
    }

    public function action(Request $request, Giro $giro, string $action): RedirectResponse
    {
        Gate::authorize('finance.payment');
        $bid = CurrentBusiness::id();
        if ($action === 'clear') {
            $d = $request->validate(['cash_account_id' => ['required', Rule::exists('cash_accounts', 'id')->where('business_id', $bid)], 'date' => ['required', 'date']],
                ['cash_account_id.required' => 'Pilih rekening tempat giro dicairkan.']);
            $this->service->clear($giro, (int) $d['cash_account_id'], $d['date']);

            return back()->with('success', "Giro {$giro->giro_number} cair; saldo bank diperbarui.");
        }
        $d = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255'], 'date' => ['nullable', 'date']], ['reason.required' => 'Isi alasannya.']);
        if ($action === 'bounce') {
            $this->service->bounce($giro, $d['reason'], $d['date'] ?? now()->toDateString());

            return back()->with('success', 'Giro ditandai ditolak; tagihan faktur dibuka kembali.');
        }
        $this->service->void($giro, $d['reason']);

        return back()->with('success', 'Giro dibatalkan.');
    }
}
