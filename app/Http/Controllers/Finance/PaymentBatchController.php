<?php

namespace App\Http\Controllers\Finance;

use App\Domain\Finance\PaymentBatchService;
use App\Domain\Proofs\ProofService;
use App\Domain\Support\CurrentBusiness;
use App\Http\Controllers\Controller;
use App\Models\CashAccount;
use App\Models\Customer;
use App\Models\PaymentBatch;
use App\Models\PaymentMethod;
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

/** Kas/Bank › Penerimaan (piutang) & Pembayaran (hutang): satu dokumen untuk banyak faktur. */
class PaymentBatchController extends Controller
{
    public function __construct(private PaymentBatchService $service) {}

    public function index(Request $request, string $type): Response
    {
        Gate::authorize('finance.view');
        $receivable = $type === 'receivable';
        $f = array_merge(['q' => '', 'from' => '', 'to' => ''], array_filter($request->only(['q', 'from', 'to']), 'is_string'));
        $rows = PaymentBatch::with(['customer:id,name', 'supplier:id,name', 'cashAccount:id,name', 'method:id,name', 'creator:id,name',
            $receivable ? 'salePayments.sale:id,number,date' : 'supplierPayments.invoice:id,number,date'])
            ->where('type', $type)
            ->when($f['q'], fn ($w, $q) => $w->where(fn ($s) => $s->where('number', 'like', "%{$q}%")->orWhere('reference', 'like', "%{$q}%")
                ->orWhereHas($receivable ? 'customer' : 'supplier', fn ($c) => $c->where('name', 'like', "%{$q}%"))))
            ->when(preg_match('/^\d{4}-\d{2}-\d{2}$/', $f['from']), fn ($w) => $w->whereDate('date', '>=', $f['from']))
            ->when(preg_match('/^\d{4}-\d{2}-\d{2}$/', $f['to']), fn ($w) => $w->whereDate('date', '<=', $f['to']))
            ->latest('date')->latest('id')->paginate(25)->withQueryString()
            ->through(fn (PaymentBatch $b) => ['id' => $b->id, 'number' => $b->number, 'date' => $b->date, 'party' => $b->partyName(), 'total' => $b->total,
                'count' => $b->invoice_count, 'cash_account' => $b->cashAccount?->name, 'method' => $b->method?->name, 'reference' => $b->reference, 'notes' => $b->notes,
                'user' => $b->creator?->name,
                'lines' => $receivable
                    ? $b->salePayments->map(fn ($p) => ['number' => $p->sale?->number, 'url' => "/sales/{$p->sale_id}", 'amount' => $p->amount])
                    : $b->supplierPayments->map(fn ($p) => ['number' => $p->invoice?->number, 'url' => "/purchases/invoices/{$p->purchase_invoice_id}", 'amount' => $p->amount])]);
        $opt = fn ($rows) => $rows->map(fn ($r) => ['value' => (string) $r->id, 'label' => $r->name])->values();

        return Inertia::render('finance/payment-batches', [
            'type' => $type, 'rows' => $rows, 'filters' => $f,
            'outstanding' => (string) ($receivable ? Sale::where('status', 'posted')->whereNotNull('customer_id')->sum('balance_due')
                : PurchaseInvoice::where('status', 'posted')->sum('balance_due')),
            'options' => [
                // hanya pihak yang masih punya tagihan terbuka
                'parties' => $receivable
                    ? $opt(Customer::whereIn('id', Sale::where('status', 'posted')->where('balance_due', '>', 0)->whereNotNull('customer_id')->select('customer_id'))->orderBy('name')->get(['id', 'name']))
                    : $opt(Supplier::whereIn('id', PurchaseInvoice::where('status', 'posted')->where('balance_due', '>', 0)->select('supplier_id'))->orderBy('name')->get(['id', 'name'])),
                'cash_accounts' => $opt(CashAccount::where('is_active', true)->orderBy('name')->get(['id', 'name'])),
                'methods' => PaymentMethod::where('is_active', true)->where('type', '!=', 'credit')->orderBy('name')->get(['id', 'name', 'type', 'cash_account_id'])
                    ->map(fn ($m) => ['value' => (string) $m->id, 'label' => $m->name, 'type' => $m->type, 'cash_account_id' => $m->cash_account_id ? (string) $m->cash_account_id : null]),
            ],
            'proof_required' => ProofService::required('payment_batch'),
            'can' => ['manage' => $request->user()->can('finance.payment')],
        ]);
    }

    /** Faktur yang belum lunas milik satu pelanggan/supplier, urut jatuh tempo (paling lama dulu). */
    public function invoices(Request $request, string $type): JsonResponse
    {
        Gate::authorize('finance.view');
        $party = (int) $request->query('party');
        $rows = $type === 'receivable'
            ? Sale::where('customer_id', $party)->where('status', 'posted')->where('balance_due', '>', 0)->orderByRaw('COALESCE(due_date, date)')->orderBy('id')
                ->get(['id', 'number', 'date', 'due_date', 'total', 'balance_due'])
            : PurchaseInvoice::where('supplier_id', $party)->where('status', 'posted')->where('balance_due', '>', 0)->orderByRaw('COALESCE(due_date, date)')->orderBy('id')
                ->get(['id', 'number', 'supplier_invoice_number', 'date', 'due_date', 'total', 'balance_due']);

        return response()->json($rows->map(fn ($r) => ['id' => $r->id, 'number' => $r->number, 'ref' => $r->supplier_invoice_number ?? null, 'date' => $r->date,
            'due_date' => $r->due_date, 'total' => $r->total, 'balance_due' => $r->balance_due]));
    }

    public function store(Request $request, string $type): RedirectResponse
    {
        Gate::authorize('finance.payment');
        $bid = CurrentBusiness::id();
        $receivable = $type === 'receivable';
        $data = $request->validate([
            'party_id' => ['required', Rule::exists($receivable ? 'customers' : 'suppliers', 'id')->where('business_id', $bid)],
            'payment_method_id' => [$receivable ? 'required' : 'nullable', Rule::exists('payment_methods', 'id')->where('business_id', $bid)],
            'cash_account_id' => [$receivable ? 'nullable' : 'required', Rule::exists('cash_accounts', 'id')->where('business_id', $bid)],
            'date' => ['required', 'date', 'before_or_equal:'.now()->addDay()->toDateString()],
            'reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:255'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.invoice_id' => ['required', 'integer'],
            'lines.*.amount' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'proof_ids' => ['nullable', 'array', 'max:10'], 'proof_ids.*' => ['integer'],
        ], ['party_id.required' => $receivable ? 'Pilih pelanggan.' : 'Pilih supplier.', 'payment_method_id.required' => 'Pilih cara pembayaran.',
            'cash_account_id.required' => 'Pilih akun kas/bank.', 'lines.required' => 'Pilih faktur yang dibayar.']);

        $proofIds = $data['proof_ids'] ?? [];
        $proofs = app(ProofService::class);
        // tunai di kasir/kantor dibuktikan kuitansi sistem; transfer/QRIS/kartu & pembayaran ke supplier wajib bukti
        $method = $receivable ? PaymentMethod::find($data['payment_method_id']) : null;
        if (! $receivable || $method?->type !== 'cash') {
            $proofs->requireProofs('payment_batch', $proofIds);
        }
        $batch = $this->service->create([
            'type' => $type, 'customer_id' => $receivable ? (int) $data['party_id'] : null, 'supplier_id' => $receivable ? null : (int) $data['party_id'],
            'payment_method_id' => $data['payment_method_id'] ?? null, 'cash_account_id' => $data['cash_account_id'] ?? null, 'date' => $data['date'],
            'reference' => $data['reference'] ?? null, 'notes' => $data['notes'] ?? null, 'lines' => $data['lines'],
        ]);
        $warnings = $proofs->attach($batch, $proofIds, 'payment_batch');

        return back()->with('success', PaymentBatch::TYPES[$type]." {$batch->number} dicatat untuk {$batch->invoice_count} faktur (Rp".number_format((float) $batch->total, 0, ',', '.').').')
            ->with('warning', $warnings ? implode(' ', $warnings) : null);
    }
}
