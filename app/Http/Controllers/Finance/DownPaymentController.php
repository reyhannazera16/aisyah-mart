<?php

namespace App\Http\Controllers\Finance;

use App\Domain\Finance\DownPaymentService;
use App\Domain\Proofs\ProofService;
use App\Domain\Support\CurrentBusiness;
use App\Http\Controllers\Controller;
use App\Models\CashAccount;
use App\Models\Customer;
use App\Models\DownPayment;
use App\Models\PurchaseInvoice;
use App\Models\Sale;
use App\Models\Supplier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Uang muka pelanggan & supplier: terima/bayar, pakai untuk melunasi faktur, batalkan. */
class DownPaymentController extends Controller
{
    public function __construct(private DownPaymentService $service) {}

    public function index(Request $request): Response
    {
        Gate::authorize('finance.view');
        $f = array_merge(['party_type' => 'customer', 'status' => '', 'q' => ''], array_filter($request->only(['party_type', 'status', 'q'])));
        $rows = DownPayment::with(['customer:id,name', 'supplier:id,name', 'cashAccount:id,name', 'applications.applicable'])
            ->where('party_type', $f['party_type'])
            ->when($f['status'], fn ($w, $v) => $w->where('status', $v))
            ->when($f['q'], fn ($w, $q) => $w->where(fn ($s) => $s->where('number', 'like', "%{$q}%")
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$q}%"))->orWhereHas('supplier', fn ($c) => $c->where('name', 'like', "%{$q}%"))))
            ->latest('date')->latest('id')->paginate(25)->withQueryString()
            ->through(fn (DownPayment $d) => ['id' => $d->id, 'number' => $d->number, 'date' => $d->date, 'party' => $d->partyName(),
                'party_id' => $d->customer_id ?? $d->supplier_id, 'amount' => $d->amount, 'applied' => $d->applied_amount, 'remaining' => $d->remaining(),
                'cash_account' => $d->cashAccount?->name, 'reference' => $d->reference, 'status' => $d->status, 'status_label' => DownPayment::STATUSES[$d->status],
                'applications' => $d->applications->map(fn ($a) => ['number' => $a->applicable?->number, 'amount' => $a->amount, 'date' => $a->date])]);

        return Inertia::render('finance/down-payments', [
            'rows' => $rows, 'filters' => $f,
            'summary' => [
                'customer' => (string) DownPayment::where('party_type', 'customer')->where('status', 'open')->selectRaw('COALESCE(SUM(amount - applied_amount), 0) as s')->value('s'),
                'supplier' => (string) DownPayment::where('party_type', 'supplier')->where('status', 'open')->selectRaw('COALESCE(SUM(amount - applied_amount), 0) as s')->value('s'),
            ],
            'options' => [
                'customers' => Customer::where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($r) => ['value' => (string) $r->id, 'label' => $r->name]),
                'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($r) => ['value' => (string) $r->id, 'label' => $r->name]),
                'cash_accounts' => CashAccount::where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($r) => ['value' => (string) $r->id, 'label' => $r->name]),
            ],
            'proof_required' => ProofService::required('down_payment'),
            'can' => ['manage' => $request->user()->can('finance.payment')],
        ]);
    }

    /** Faktur terbuka milik pihak yang sama (untuk dialog "Pakai uang muka"). */
    public function openInvoices(DownPayment $downPayment)
    {
        Gate::authorize('finance.view');
        $rows = $downPayment->party_type === 'customer'
            ? Sale::where('customer_id', $downPayment->customer_id)->where('status', 'posted')->where('balance_due', '>', 0)->orderBy('date')->get(['id', 'number', 'date', 'balance_due'])
            : PurchaseInvoice::where('supplier_id', $downPayment->supplier_id)->where('status', 'posted')->where('balance_due', '>', 0)->orderBy('date')->get(['id', 'number', 'date', 'balance_due']);

        return response()->json($rows->map(fn ($r) => ['id' => $r->id, 'number' => $r->number, 'date' => $r->date, 'balance_due' => $r->balance_due]));
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('finance.payment');
        $bid = CurrentBusiness::id();
        $data = $request->validate([
            'party_type' => ['required', 'in:customer,supplier'],
            'customer_id' => ['required_if:party_type,customer', 'nullable', Rule::exists('customers', 'id')->where('business_id', $bid)],
            'supplier_id' => ['required_if:party_type,supplier', 'nullable', Rule::exists('suppliers', 'id')->where('business_id', $bid)],
            'date' => ['required', 'date', 'before_or_equal:'.now()->addDay()->toDateString()],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999999'],
            'cash_account_id' => ['required', Rule::exists('cash_accounts', 'id')->where('business_id', $bid)],
            'reference' => ['nullable', 'string', 'max:100'], 'notes' => ['nullable', 'string', 'max:255'],
            'proof_ids' => ['nullable', 'array', 'max:10'], 'proof_ids.*' => ['integer'],
        ], ['customer_id.required_if' => 'Pilih pelanggan.', 'supplier_id.required_if' => 'Pilih supplier.']);
        $proofIds = $data['proof_ids'] ?? [];
        unset($data['proof_ids']);
        $proofs = app(ProofService::class);
        $proofs->requireProofs('down_payment', $proofIds);
        $dp = $this->service->create($data);
        $warnings = $proofs->attach($dp, $proofIds, 'down_payment');

        return back()->with('success', "Uang muka {$dp->number} dicatat.")->with('warning', $warnings ? implode(' ', $warnings) : null);
    }

    public function apply(Request $request, DownPayment $downPayment): RedirectResponse
    {
        Gate::authorize('finance.payment');
        $data = $request->validate(['invoice_id' => ['required', 'integer'], 'amount' => ['required', 'numeric', 'gt:0'], 'date' => ['nullable', 'date']]);
        $target = $downPayment->party_type === 'customer' ? Sale::findOrFail($data['invoice_id']) : PurchaseInvoice::findOrFail($data['invoice_id']);
        $this->service->apply($downPayment, $target, (string) $data['amount'], $data['date'] ?? null);

        return back()->with('success', "Uang muka dipakai untuk {$target->number}.");
    }

    public function void(Request $request, DownPayment $downPayment): RedirectResponse
    {
        Gate::authorize('finance.payment');
        $this->service->void($downPayment, $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']])['reason']);

        return back()->with('success', 'Uang muka dibatalkan; kas dikembalikan.');
    }
}
