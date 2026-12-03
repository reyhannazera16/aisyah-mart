<?php

namespace App\Http\Controllers\Finance;

use App\Domain\Finance\AdjustmentNoteService;
use App\Domain\Proofs\ProofService;
use App\Domain\Support\CurrentBusiness;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\AdjustmentNote;
use App\Models\Customer;
use App\Models\Sale;
use App\Models\Supplier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Nota potong: nota kredit untuk pelanggan, nota debit dari supplier. */
class AdjustmentNoteController extends Controller
{
    public function __construct(private AdjustmentNoteService $service) {}

    public function index(Request $request): Response
    {
        Gate::authorize('finance.view');
        $f = array_merge(['party_type' => 'customer', 'status' => '', 'q' => ''], array_filter($request->only(['party_type', 'status', 'q'])));
        $f['party_type'] = $f['party_type'] === 'supplier' ? 'supplier' : 'customer';
        $types = $f['party_type'] === 'customer' ? AdjustmentNoteService::CUSTOMER_ACCOUNT_TYPES : AdjustmentNoteService::SUPPLIER_ACCOUNT_TYPES;

        return Inertia::render('finance/notes', [
            'rows' => AdjustmentNote::with(['customer:id,name', 'supplier:id,name', 'invoice', 'account:id,code,name', 'creator:id,name'])->where('party_type', $f['party_type'])
                ->when($f['status'], fn ($w, $v) => $w->where('status', $v))
                ->when($f['q'], fn ($w, $q) => $w->where(fn ($s) => $s->where('number', 'like', "%{$q}%")->orWhere('reason', 'like', "%{$q}%")
                    ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$q}%"))->orWhereHas('supplier', fn ($c) => $c->where('name', 'like', "%{$q}%"))))
                ->latest('date')->latest('id')->paginate(25)->withQueryString()
                ->through(fn (AdjustmentNote $n) => ['id' => $n->id, 'number' => $n->number, 'date' => $n->date, 'party' => $n->partyName(), 'amount' => $n->amount,
                    'reason' => $n->reason, 'account' => $n->account ? "{$n->account->code} · {$n->account->name}" : null, 'status' => $n->status, 'void_reason' => $n->void_reason,
                    'creator' => $n->creator?->name,
                    'invoice' => $n->invoice ? ['number' => $n->invoice->number, 'url' => $n->invoice instanceof Sale ? "/sales/{$n->invoice_id}" : "/purchases/invoices/{$n->invoice_id}"] : null]),
            'filters' => $f,
            'options' => [
                'parties' => $f['party_type'] === 'customer'
                    ? Customer::where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($r) => ['value' => (string) $r->id, 'label' => $r->name])
                    : Supplier::where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($r) => ['value' => (string) $r->id, 'label' => $r->name]),
                'accounts' => Account::where('is_postable', true)->where('is_active', true)->whereIn('type', $types)->orderBy('code')->get(['id', 'code', 'name', 'system_key'])
                    ->map(fn ($a) => ['value' => (string) $a->id, 'label' => "{$a->code} · {$a->name}", 'default' => in_array($a->system_key, ['sales_discount', 'purchase_discount'], true)]),
            ],
            'preset' => $request->only(['invoice', 'party']),
            'proof_required' => ProofService::required('adjustment_note'),
            'can' => ['manage' => $request->user()->can('finance.payment')],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('finance.payment');
        $bid = CurrentBusiness::id();
        $data = $request->validate([
            'party_type' => ['required', 'in:customer,supplier'],
            'invoice_id' => ['required', 'integer'],
            'date' => ['required', 'date', 'before_or_equal:'.now()->addDay()->toDateString()],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999999'],
            'account_id' => ['nullable', Rule::exists('accounts', 'id')->where('business_id', $bid)],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'proof_ids' => ['nullable', 'array', 'max:10'], 'proof_ids.*' => ['integer'],
        ], ['invoice_id.required' => 'Pilih faktur.', 'reason.required' => 'Tulis alasan potongan (mis. klaim barang rusak, potongan harga).']);
        $proofIds = $data['proof_ids'] ?? [];
        unset($data['proof_ids']);
        $proofs = app(ProofService::class);
        $proofs->requireProofs('adjustment_note', $proofIds);
        $note = $this->service->create($data);
        $warnings = $proofs->attach($note, $proofIds, 'adjustment_note');

        return redirect("/finance/notes?party_type={$note->party_type}")->with('success', "{$note->number} dicatat; sisa tagihan {$note->invoice->number} berkurang.")
            ->with('warning', $warnings ? implode(' ', $warnings) : null);
    }

    public function void(Request $request, AdjustmentNote $note): RedirectResponse
    {
        Gate::authorize('finance.payment');
        $this->service->void($note, $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']], ['reason.required' => 'Isi alasan pembatalan.'])['reason']);

        return back()->with('success', 'Nota dibatalkan; tagihan dikembalikan.');
    }
}
