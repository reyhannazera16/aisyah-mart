<?php

namespace App\Http\Controllers\Purchasing;

use App\Domain\Proofs\ProofService;
use App\Domain\Purchasing\PurchasingService;
use App\Domain\Support\CurrentBusiness;
use App\Http\Controllers\Controller;
use App\Models\CashAccount;
use App\Models\GoodsReceipt;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\Warehouse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Pembelian: Purchase Order, penerimaan barang, faktur & hutang, pembayaran, retur.
 */
class PurchaseController extends Controller
{
    public const PO_STATUSES = ['draft' => 'Draft', 'approved' => 'Disetujui', 'partial' => 'Diterima sebagian', 'received' => 'Diterima lengkap', 'closed' => 'Ditutup', 'cancelled' => 'Dibatalkan'];

    public function __construct(private PurchasingService $service) {}

    // ---------------- PO ----------------
    public function orders(Request $request): Response
    {
        Gate::authorize('purchase.view');
        $f = array_merge(['q' => '', 'status' => ''], $request->only(['q', 'status']));

        return Inertia::render('purchases/orders', [
            'orders' => PurchaseOrder::with('supplier:id,name')->withCount('items')
                ->when($f['q'], fn ($w, $q) => $w->where(fn ($s) => $s->where('number', 'like', "%{$q}%")->orWhereHas('supplier', fn ($x) => $x->where('name', 'like', "%{$q}%"))))
                ->when($f['status'], fn ($w, $v) => $w->where('status', $v))
                ->latest('id')->paginate(20)->withQueryString()
                ->through(fn ($o) => array_merge($o->only(['id', 'number', 'date', 'expected_date', 'total', 'status', 'items_count']), ['supplier' => $o->supplier?->name, 'status_label' => self::PO_STATUSES[$o->status]])),
            'filters' => $f,
            'statuses' => collect(self::PO_STATUSES)->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
            'can' => ['create' => $request->user()->can('purchase.create')],
        ]);
    }

    public function createOrder(): Response
    {
        Gate::authorize('purchase.create');

        return Inertia::render('purchases/order-form', ['order' => null] + $this->options());
    }

    public function editOrder(PurchaseOrder $order): Response|RedirectResponse
    {
        Gate::authorize('purchase.create');
        if ($order->status !== 'draft') {
            return redirect()->route('purchases.orders.show', $order)->with('error', 'PO yang sudah disetujui tidak dapat diubah.');
        }
        $order->load(['items.product:id,sku,name,base_unit_id', 'items.product.units.unit:id,code']);

        return Inertia::render('purchases/order-form', ['order' => $order] + $this->options());
    }

    public function storeOrder(Request $request, ?PurchaseOrder $order = null): RedirectResponse
    {
        Gate::authorize('purchase.create');
        $bid = CurrentBusiness::id();
        $data = $request->validate([
            'supplier_id' => ['required', Rule::exists('suppliers', 'id')->where('business_id', $bid)],
            'warehouse_id' => ['required', Rule::exists('warehouses', 'id')->where('business_id', $bid)->where('is_transit', false)],
            'date' => ['required', 'date'],
            'expected_date' => ['nullable', 'date', 'after_or_equal:date'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'submit' => ['boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'distinct', Rule::exists('products', 'id')->where('business_id', $bid)->where('is_purchasable', true)],
            'items.*.unit_id' => ['nullable', 'integer'],
            'items.*.qty' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.discount' => ['nullable', 'numeric', 'min:0'],
            'items.*.tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ], ['items.required' => 'Tambahkan minimal satu barang.', 'items.*.product_id.distinct' => 'Produk yang sama tercantum dua kali.']);
        $po = $this->service->savePo($data, $order?->exists ? $order : null);

        return redirect()->route('purchases.orders.show', $po)->with('success', $po->status === 'approved' ? "PO {$po->number} disetujui dan siap diterima." : "PO {$po->number} disimpan.");
    }

    public function showOrder(Request $request, PurchaseOrder $order): Response
    {
        Gate::authorize('purchase.view');
        $order->load(['items.product:id,sku,name', 'items.unit:id,code', 'supplier', 'warehouse:id,name', 'creator:id,name', 'approver:id,name', 'receipts' => fn ($q) => $q->with('invoice:id,goods_receipt_id,number,total,payment_status')]);

        return Inertia::render('purchases/order-show', [
            'order' => array_merge($order->toArray(), ['status_label' => self::PO_STATUSES[$order->status]]),
            'can' => [
                'edit' => $order->status === 'draft' && $request->user()->can('purchase.create'),
                'approve' => $order->status === 'draft' && $request->user()->can('purchase.approve'),
                'receive' => in_array($order->status, ['approved', 'partial'], true) && $request->user()->can('purchase.create'),
                'cancel' => in_array($order->status, ['draft', 'approved', 'partial'], true) && $request->user()->can('purchase.void'),
            ],
        ]);
    }

    public function approveOrder(PurchaseOrder $order): RedirectResponse
    {
        Gate::authorize('purchase.approve');
        $this->service->approvePo($order);

        return back()->with('success', 'PO disetujui.');
    }

    public function cancelOrder(Request $request, PurchaseOrder $order): RedirectResponse
    {
        Gate::authorize('purchase.void');
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']])['reason'];
        $this->service->cancelPo($order, $reason);

        return back()->with('success', 'PO dibatalkan/ditutup.');
    }

    // ---------------- Penerimaan ----------------
    public function receipts(Request $request): Response
    {
        Gate::authorize('purchase.view');
        $q = (string) $request->query('q', '');

        return Inertia::render('purchases/receipts', [
            'receipts' => GoodsReceipt::with(['supplier:id,name', 'purchaseOrder:id,number', 'warehouse:id,name', 'invoice:id,goods_receipt_id,number,total'])->withCount('items')
                ->when($q, fn ($w) => $w->where(fn ($s) => $s->where('number', 'like', "%{$q}%")->orWhere('supplier_delivery_number', $q)->orWhereHas('supplier', fn ($x) => $x->where('name', 'like', "%{$q}%"))))
                ->latest('id')->paginate(20)->withQueryString()
                ->through(fn ($g) => ['id' => $g->id, 'number' => $g->number, 'date' => $g->date, 'supplier' => $g->supplier?->name, 'po' => $g->purchaseOrder?->number,
                    'warehouse' => $g->warehouse?->name, 'items_count' => $g->items_count, 'invoice_id' => $g->invoice?->id, 'invoice' => $g->invoice?->number, 'total' => $g->invoice?->total, 'status' => $g->status]),
            'filters' => ['q' => $q],
            'can' => ['create' => $request->user()->can('purchase.create')],
        ]);
    }

    public function createReceipt(Request $request): Response
    {
        Gate::authorize('purchase.create');
        $po = $request->integer('po') ? PurchaseOrder::with(['items.product:id,sku,name,use_serial,container_product_id', 'items.product.container:id,name', 'items.unit:id,code', 'supplier:id,name'])->find($request->integer('po')) : null;

        return Inertia::render('purchases/receipt-form', ['order' => $po] + $this->options());
    }

    public function storeReceipt(Request $request): RedirectResponse
    {
        Gate::authorize('purchase.create');
        $bid = CurrentBusiness::id();
        $data = $request->validate([
            'purchase_order_id' => ['nullable', Rule::exists('purchase_orders', 'id')->where('business_id', $bid)],
            'supplier_id' => ['required_without:purchase_order_id', 'nullable', Rule::exists('suppliers', 'id')->where('business_id', $bid)],
            'warehouse_id' => ['required', Rule::exists('warehouses', 'id')->where('business_id', $bid)->where('is_transit', false)],
            'date' => ['required', 'date'],
            'supplier_delivery_number' => ['nullable', 'string', 'max:60'],
            'supplier_invoice_number' => ['nullable', 'string', 'max:60'],
            'extra_cost' => ['nullable', 'numeric', 'min:0'],
            'allow_over' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.purchase_order_item_id' => ['nullable', 'integer'],
            'items.*.product_id' => ['required', Rule::exists('products', 'id')->where('business_id', $bid)->where('track_stock', true)],
            'items.*.unit_id' => ['nullable', 'integer'],
            'items.*.qty' => ['required', 'numeric', 'min:0'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.discount' => ['nullable', 'numeric', 'min:0'],
            'items.*.serials' => ['nullable', 'array', 'max:10000'], 'items.*.serials.*' => ['nullable', 'string', 'max:100'],
            'items.*.tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.container_return' => ['nullable', 'numeric', 'min:0'],
            'proof_ids' => ['nullable', 'array', 'max:10'],
            'proof_ids.*' => ['integer'],
        ], ['supplier_id.required_without' => 'Pilih supplier.', 'items.required' => 'Tambahkan barang yang diterima.']);
        $proofIds = $data['proof_ids'] ?? [];
        unset($data['proof_ids']);
        $proofs = app(ProofService::class);
        $proofs->requireProofs('goods_receipt', $proofIds);
        [$gr, $warnings] = $this->service->receive($data);
        $warnings = array_merge($warnings, $proofs->attach($gr, $proofIds, 'goods_receipt'));
        $msg = "Penerimaan {$gr->number} diposting. Stok & HPP diperbarui, faktur {$gr->invoice?->number} tercatat sebagai hutang.";

        return redirect()->route('purchases.invoices.show', $gr->invoice)->with('success', $msg.($warnings ? ' Peringatan: '.implode(' ', $warnings) : ''));
    }

    public function voidReceipt(Request $request, GoodsReceipt $receipt): RedirectResponse
    {
        Gate::authorize('purchase.void');
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']])['reason'];
        $this->service->voidReceipt($receipt, $reason);

        return back()->with('success', "Penerimaan {$receipt->number} dibatalkan.");
    }

    // ---------------- Faktur & hutang ----------------
    public function invoices(Request $request): Response
    {
        Gate::authorize('purchase.view');
        $f = array_merge(['q' => '', 'payment_status' => '', 'overdue' => ''], $request->only(['q', 'payment_status', 'overdue']));
        $base = PurchaseInvoice::where('status', 'posted');

        return Inertia::render('purchases/invoices', [
            'invoices' => (clone $base)->with('supplier:id,name')
                ->when($f['q'], fn ($w, $q) => $w->where(fn ($s) => $s->where('number', 'like', "%{$q}%")->orWhere('supplier_invoice_number', $q)->orWhereHas('supplier', fn ($x) => $x->where('name', 'like', "%{$q}%"))))
                ->when($f['payment_status'], fn ($w, $v) => $w->where('payment_status', $v))
                ->when($f['overdue'] === '1', fn ($w) => $w->where('balance_due', '>', 0)->where('due_date', '<', now()->toDateString()))
                ->orderByRaw("payment_status = 'paid'")->orderBy('due_date')->paginate(25)->withQueryString()
                ->through(fn ($i) => array_merge($i->only(['id', 'number', 'supplier_invoice_number', 'date', 'due_date', 'total', 'paid_amount', 'balance_due', 'payment_status']), ['supplier' => $i->supplier?->name])),
            'summary' => [
                'payable' => (string) (clone $base)->sum('balance_due'),
                'overdue' => (string) (clone $base)->where('balance_due', '>', 0)->where('due_date', '<', now()->toDateString())->sum('balance_due'),
                'due_week' => (string) (clone $base)->where('balance_due', '>', 0)->whereBetween('due_date', [now()->toDateString(), now()->addDays(7)->toDateString()])->sum('balance_due'),
            ],
            'filters' => $f,
        ]);
    }

    public function showInvoice(Request $request, PurchaseInvoice $invoice): Response
    {
        Gate::authorize('purchase.view');
        $invoice->load(['items.product:id,sku,name', 'supplier', 'goodsReceipt.items.product:id,sku,name', 'goodsReceipt.items.unit:id,code', 'goodsReceipt.warehouse:id,name',
            'goodsReceipt.purchaseOrder:id,number', 'payments.cashAccount:id,name', 'payments.creator:id,name', 'returns.items.product:id,name', 'creator:id,name']);

        return Inertia::render('purchases/invoice-show', [
            'invoice' => $invoice,
            'cash_accounts' => CashAccount::where('is_active', true)->get(['id', 'name', 'balance'])->map(fn ($a) => ['value' => (string) $a->id, 'label' => $a->name.' (saldo '.number_format((float) $a->balance, 0, ',', '.').')']),
            'can' => [
                'pay' => $invoice->status === 'posted' && $invoice->balance_due > 0 && $request->user()->can('finance.payment'),
                'return' => $invoice->status === 'posted' && $invoice->goods_receipt_id && $request->user()->can('purchase.return'),
                'void' => $invoice->status === 'posted' && $invoice->goods_receipt_id && $invoice->paid_amount == 0 && $invoice->returned_amount == 0 && $request->user()->can('purchase.void'),
            ],
        ]);
    }

    public function pay(Request $request, PurchaseInvoice $invoice): RedirectResponse
    {
        Gate::authorize('finance.payment');
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0'],
            'cash_account_id' => ['required', Rule::exists('cash_accounts', 'id')->where('business_id', CurrentBusiness::id())],
            'date' => ['nullable', 'date'],
            'reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:255'],
            'proof_ids' => ['nullable', 'array', 'max:10'],
            'proof_ids.*' => ['integer'],
        ]);
        $proofIds = $data['proof_ids'] ?? [];
        unset($data['proof_ids']);
        $proofs = app(ProofService::class);
        $proofs->requireProofs('supplier_payment', $proofIds);
        $p = $this->service->pay($invoice, $data);
        $warnings = $proofs->attach($p, $proofIds, 'supplier_payment');

        return back()->with('success', "Pembayaran {$p->number} dicatat.")->with('warning', $warnings ? implode(' ', $warnings) : null);
    }

    public function storeReturn(Request $request, PurchaseInvoice $invoice): RedirectResponse
    {
        Gate::authorize('purchase.return');
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'settlement' => ['required', Rule::in(['reduce_payable', 'refund'])],
            'cash_account_id' => ['nullable', 'required_if:settlement,refund', Rule::exists('cash_accounts', 'id')->where('business_id', CurrentBusiness::id())],
            'items' => ['required', 'array'],
            'items.*.goods_receipt_item_id' => ['required', 'integer'],
            'items.*.qty' => ['required', 'numeric', 'min:0'],
        ]);
        $r = $this->service->returnGoods($invoice, $data);

        return back()->with('success', "Retur {$r->number} tersimpan. Stok berkurang dan hutang/kas disesuaikan.");
    }

    private function options(): array
    {
        $opt = fn ($rows) => $rows->map(fn ($r) => ['value' => (string) $r->id, 'label' => $r->name])->values();

        return [
            'suppliers' => $opt(Supplier::where('is_active', true)->orderBy('name')->get(['id', 'name'])),
            'warehouses' => $opt(Warehouse::where('is_active', true)->where('is_transit', false)->orderByDesc('is_default')->get(['id', 'name'])),
        ];
    }
}
