<?php

namespace App\Http\Controllers\Sales;

use App\Domain\Proofs\ProofService;
use App\Domain\Sales\ReceiptService;
use App\Domain\Sales\ReceiptText;
use App\Domain\Sales\SaleService;
use App\Domain\Sales\SalesReturnService;
use App\Domain\Support\CurrentBusiness;
use App\Domain\Support\Tagging;
use App\Http\Controllers\Controller;
use App\Models\CashAccount;
use App\Models\Channel;
use App\Models\Delivery;
use App\Models\Employee;
use App\Models\PaymentMethod;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\SerialMovement;
use App\Models\Warehouse;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class SaleController extends Controller
{
    public function __construct(private SaleService $sales, private SalesReturnService $returns) {}

    public function index(Request $request): Response
    {
        Gate::authorize('sale.view');
        $canCost = $request->user()->can('report.financial');
        $f = array_merge(['q' => '', 'status' => '', 'payment_status' => '', 'source' => '', 'from' => now()->subDays(6)->toDateString(), 'to' => now()->toDateString()],
            array_filter($request->only(['q', 'status', 'payment_status', 'source', 'from', 'to'])));

        $query = Sale::with(['customer:id,name', 'creator:id,name', 'receipt:id,sale_id,number,status'])
            ->whereBetween('date', [$f['from'].' 00:00:00', $f['to'].' 23:59:59'])
            ->when($f['q'], fn ($w, $q) => $w->where(fn ($s) => $s->where('number', 'like', "%{$q}%")->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$q}%"))->orWhereHas('receipt', fn ($r) => $r->where('number', $q))))
            ->when($f['status'], fn ($w, $v) => $w->where('status', $v))
            ->when($f['payment_status'], fn ($w, $v) => $w->where('payment_status', $v)->where('status', 'posted'))
            ->when($f['source'], fn ($w, $v) => $w->where('source', $v));
        $sum = (clone $query)->where('status', 'posted')->selectRaw('COUNT(*) c, SUM(total) total, SUM(net_amount) net, SUM(gross_profit) gp, SUM(balance_due) due')->first();

        return Inertia::render('sales/index', [
            'sales' => $query->latest('date')->latest('id')->paginate(25)->withQueryString()->through(fn (Sale $s) => [
                'id' => $s->id, 'number' => $s->number, 'date' => $s->date, 'source' => $s->source, 'customer' => $s->customer?->name ?? 'Umum', 'total' => $s->total,
                'balance_due' => $s->balance_due, 'gross_profit' => $canCost ? $s->gross_profit : null, 'payment_status' => $s->payment_status, 'status' => $s->status,
                'cashier' => $s->creator?->name, 'receipt' => $s->receipt?->number,
            ]),
            'summary' => ['count' => (int) $sum->c, 'total' => $sum->total ?? 0, 'net' => $sum->net ?? 0, 'gross_profit' => $canCost ? ($sum->gp ?? 0) : null, 'due' => $sum->due ?? 0],
            'filters' => $f,
            'can' => ['create' => $request->user()->can('sale.create'), 'pos' => $request->user()->can('sale.pos')],
        ]);
    }

    public function create(Request $request): Response
    {
        Gate::authorize('sale.create');

        return Inertia::render('sales/form', $this->formOptions($request));
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('sale.create');
        $bid = CurrentBusiness::id();
        $data = $request->validate([
            'date' => ['required', 'date'],
            'due_date' => ['nullable', 'date', 'after_or_equal:date'],
            'customer_id' => ['nullable', Rule::exists('customers', 'id')->where('business_id', $bid)],
            'warehouse_id' => ['required', Rule::exists('warehouses', 'id')->where('business_id', $bid)->where('is_transit', false)],
            'salesman_id' => ['nullable', Rule::exists('employees', 'id')->where('business_id', $bid)],
            'channel_id' => ['nullable', Rule::exists('channels', 'id')->where('business_id', $bid)],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.unit_id' => ['nullable', 'integer'],
            'items.*.qty' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.discount' => ['nullable', 'numeric', 'min:0'],
            'items.*.serials' => ['nullable', 'array', 'max:10000'], 'items.*.serials.*' => ['nullable', 'string', 'max:100'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'payments' => ['array'],
            'payments.*.payment_method_id' => ['required', Rule::exists('payment_methods', 'id')->where('business_id', $bid)],
            'payments.*.amount' => ['required', 'numeric', 'min:0'],
            'payments.*.reference' => ['nullable', 'string', 'max:100'],
            'shipping' => ['nullable', 'array'],
            'shipping.courier' => ['nullable', 'string', 'max:60'],
            'shipping.recipient_name' => ['nullable', 'string', 'max:100'],
            'shipping.recipient_phone' => ['nullable', 'string', 'max:30'],
            'shipping.shipping_address' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ] + Tagging::rules(), ['items.required' => 'Tambahkan minimal satu barang.']);
        $sale = $this->sales->create($data + ['source' => 'invoice', 'payments' => $data['payments'] ?? []]);

        return redirect()->route('sales.show', $sale)->with('success', "Invoice {$sale->number} tersimpan.");
    }

    public function show(Request $request, Sale $sale): Response
    {
        Gate::authorize('sale.view');
        $canCost = $request->user()->can('report.financial');
        $sale->load(['items.product:id,sku,name', 'items.unit:id,code', 'items.promotion:id,name', 'payments.method:id,name', 'payments.creator:id,name', 'customer', 'warehouse:id,name',
            'salesman:id,name', 'channel:id,name', 'creator:id,name', 'voider:id,name', 'receipt.logs.user:id,name', 'returns.items.product:id,name', 'returns.creator:id,name']);

        return Inertia::render('sales/show', [
            'sale' => array_merge($sale->toArray(), $sale->taggingSummary(), [
                'cogs_amount' => $canCost ? $sale->cogs_amount : null,
                'gross_profit' => $canCost ? $sale->gross_profit : null,
                'items' => $sale->items->map(fn ($i) => array_merge($i->toArray(), ['cogs' => $canCost ? $i->cogs : null])),
                'receipt' => $sale->receipt ? array_merge($sale->receipt->toArray(), ['status_label' => ReceiptService::STATUSES[$sale->receipt->status] ?? $sale->receipt->status]) : null,
            ]),
            'payment_methods' => PaymentMethod::where('is_active', true)->where('type', '!=', 'credit')->get(['id', 'name', 'type', 'cash_account_id'])->map(fn ($m) => ['value' => (string) $m->id, 'label' => $m->name, 'account' => (string) $m->cash_account_id, 'type' => $m->type]),
            'cash_accounts' => CashAccount::where('is_active', true)->get(['id', 'name'])->map(fn ($a) => ['value' => (string) $a->id, 'label' => $a->name]),
            'statuses' => ReceiptService::STATUSES,
            // nomor seri yang keluar lewat faktur / pengiriman ini, per produk
            'serials' => SerialMovement::join('product_serials as ps', 'ps.id', '=', 'serial_movements.product_serial_id')
                ->where('serial_movements.direction', 'out')->where('serial_movements.type', '!=', 'reversal')
                ->where(fn ($w) => $w->where(fn ($x) => $x->where('serial_movements.reference_type', $sale->getMorphClass())->where('serial_movements.reference_id', $sale->id))
                    ->when($sale->delivery_id, fn ($x) => $x->orWhere(fn ($y) => $y->where('serial_movements.reference_type', (new Delivery)->getMorphClass())->where('serial_movements.reference_id', $sale->delivery_id))))
                ->get(['ps.product_id', 'ps.serial'])->groupBy('product_id')->map(fn ($g) => $g->pluck('serial')->unique()->values()),
            'transitions' => $sale->receipt ? ReceiptService::TRANSITIONS[$sale->receipt->status] ?? [] : [],
            'can' => [
                'void' => $sale->status === 'posted' && ! $sale->is_opening && $request->user()->can('sale.void'),
                'pay' => $sale->status === 'posted' && $sale->balance_due > 0 && $request->user()->can('finance.payment'),
                'return' => $sale->status === 'posted' && ! $sale->is_opening && $request->user()->can('sale.return'),
                'receipt_status' => $request->user()->can('receipt.update_status'),
                'view_cost' => $canCost,
            ],
        ]);
    }

    public function void(Request $request, Sale $sale): RedirectResponse
    {
        Gate::authorize('sale.void');
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']], ['reason.required' => 'Alasan pembatalan wajib diisi.'])['reason'];
        $this->sales->void($sale, $reason);

        return back()->with('success', "{$sale->number} dibatalkan. Stok & kas dikembalikan dengan transaksi pembalik.");
    }

    public function pay(Request $request, Sale $sale): RedirectResponse
    {
        Gate::authorize('finance.payment');
        $bid = CurrentBusiness::id();
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0'],
            'payment_method_id' => ['required', Rule::exists('payment_methods', 'id')->where('business_id', $bid)],
            'cash_account_id' => ['nullable', Rule::exists('cash_accounts', 'id')->where('business_id', $bid)],
            'date' => ['nullable', 'date'],
            'reference' => ['nullable', 'string', 'max:100'],
            'proof_ids' => ['nullable', 'array', 'max:10'],
            'proof_ids.*' => ['integer'],
        ]);
        $proofIds = $data['proof_ids'] ?? [];
        unset($data['proof_ids']);
        $proofs = app(ProofService::class);
        // uang tunai di kasir dibuktikan struk/kuitansi sistem; transfer/QRIS/kartu wajib bukti dari bank
        if (PaymentMethod::find($data['payment_method_id'])?->type !== 'cash') {
            $proofs->requireProofs('receivable_payment', $proofIds);
        }
        $this->sales->payReceivable($sale, $data);
        $payment = SalePayment::where('sale_id', $sale->id)->where('kind', 'receivable')->latest('id')->first();
        $warnings = $payment ? $proofs->attach($payment, $proofIds, 'receivable_payment') : [];

        return back()->with('success', 'Pembayaran piutang dicatat.')->with('warning', $warnings ? implode(' ', $warnings) : null);
    }

    public function storeReturn(Request $request, Sale $sale): RedirectResponse
    {
        Gate::authorize('sale.return');
        $bid = CurrentBusiness::id();
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'settlement' => ['required', Rule::in(['refund', 'reduce_receivable'])],
            'cash_account_id' => ['nullable', 'required_if:settlement,refund', Rule::exists('cash_accounts', 'id')->where('business_id', $bid)],
            'items' => ['required', 'array'],
            'items.*.sale_item_id' => ['required', 'integer'],
            'items.*.qty' => ['required', 'numeric', 'min:0'],
            'items.*.condition' => ['required', Rule::in(['good', 'damaged'])],
        ], ['cash_account_id.required_if' => 'Pilih akun kas untuk pengembalian uang.', 'reason.required' => 'Alasan retur wajib diisi.']);
        $ret = $this->returns->create($sale, $data);

        return back()->with('success', "Retur {$ret->number} tersimpan.");
    }

    /** Struk/invoice siap cetak: 58mm, 80mm, A4 (HTML) atau PDF. */
    public function print(Request $request, Sale $sale)
    {
        Gate::authorize('sale.view');
        $paper = in_array($request->query('paper'), ['58mm', '80mm', 'A4', 'pdf'], true) ? $request->query('paper') : '80mm';
        $sale->load(['items.product:id,sku,name', 'items.unit:id,code', 'payments.method:id,name,type', 'customer', 'creator:id,name', 'receipt', 'warehouse:id,name']);
        $business = CurrentBusiness::get();
        $settings = collect(config('business_defaults'))->mapWithKeys(fn ($d, $k) => [$k => $business->setting($k, $d)]);
        $qr = $sale->receipt ? (new Writer(new ImageRenderer(new RendererStyle(120, 0), new SvgImageBackEnd)))->writeString($sale->receipt->number) : null;
        $logo = $business->logo_path && $settings['receipt_show_logo'] ? Storage::disk('public')->path($business->logo_path) : null;
        $view = ['sale' => $sale, 'business' => $business, 'settings' => $settings, 'qr' => $settings['receipt_show_qr'] ? $qr : null, 'paper' => $paper === 'pdf' ? 'A4' : $paper,
            'logo' => $logo && is_file($logo) ? 'data:'.mime_content_type($logo).';base64,'.base64_encode((string) file_get_contents($logo)) : null];

        if ($paper === 'pdf') {
            return Pdf::loadView('print.sale', $view + ['pdf' => true])->setPaper('a4')->download("{$sale->number}.pdf");
        }

        return response()->view('print.sale', $view + ['pdf' => false]);
    }

    /** Struk sebagai baris teks — dicetak langsung ke printer thermal USB dari browser (Chrome/Edge). */
    public function receiptText(Request $request, Sale $sale): JsonResponse
    {
        Gate::authorize('sale.view');
        $width = (int) $request->query('width', 32) === 48 ? 48 : 32;

        return response()->json(['lines' => ReceiptText::lines($sale, CurrentBusiness::get(), $width, $request->boolean('reprint'))]);
    }

    private function formOptions(Request $request): array
    {
        $opt = fn ($rows) => $rows->map(fn ($r) => ['value' => (string) $r->id, 'label' => $r->name])->values();

        return [
            'warehouses' => $opt(Warehouse::where('is_active', true)->where('is_transit', false)->orderByDesc('is_default')->get(['id', 'name'])),
            'salesmen' => $opt(Employee::where('is_salesman', true)->where('is_active', true)->get(['id', 'name'])),
            'channels' => $opt(Channel::where('is_active', true)->get(['id', 'name'])),
            'payment_methods' => PaymentMethod::where('is_active', true)->get(['id', 'name', 'type', 'requires_reference']),
            'tagging' => Tagging::options(),
            'can' => ['discount' => $request->user()->can('sale.discount'), 'price' => $request->user()->can('product.update_price')],
        ];
    }
}
