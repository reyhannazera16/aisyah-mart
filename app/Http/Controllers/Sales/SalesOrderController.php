<?php

namespace App\Http\Controllers\Sales;

use App\Domain\Sales\SalesOrderService;
use App\Domain\Support\CurrentBusiness;
use App\Domain\Support\Dec;
use App\Domain\Support\Tagging;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\Employee;
use App\Models\PaymentMethod;
use App\Models\SalesOrder;
use App\Models\Warehouse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Penawaran, Sales Order, dan Pengiriman (DO) + faktur dari DO.
 */
class SalesOrderController extends Controller
{
    public function __construct(private SalesOrderService $service) {}

    private function kind(Request $request): string
    {
        return $request->route('kind') === 'quotations' ? 'quotation' : 'order';
    }

    public function index(Request $request): Response
    {
        Gate::authorize('sale.view');
        $kind = $this->kind($request);
        $f = array_merge(['q' => '', 'status' => ''], array_filter($request->only(['q', 'status'])));
        $rows = SalesOrder::with('customer:id,name')->where('kind', $kind)
            ->when($f['q'], fn ($w, $q) => $w->where(fn ($s) => $s->where('number', 'like', "%{$q}%")->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$q}%"))))
            ->when($f['status'], fn ($w, $v) => $w->where('status', $v))
            ->latest('date')->latest('id')->paginate(25)->withQueryString()
            ->through(fn (SalesOrder $o) => ['id' => $o->id, 'number' => $o->number, 'date' => $o->date, 'customer' => $o->customer?->name, 'total' => $o->total,
                'status' => $o->status, 'status_label' => $o->statusLabel(), 'valid_until' => $o->valid_until, 'expected_date' => $o->expected_date]);

        return Inertia::render('sales/orders', [
            'kind' => $kind, 'rows' => $rows, 'filters' => $f,
            'statuses' => collect($kind === 'quotation' ? SalesOrder::QUOTATION_STATUSES : SalesOrder::ORDER_STATUSES)->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
            'can' => ['create' => $request->user()->can('sale.order')],
        ]);
    }

    public function form(Request $request, ?SalesOrder $order = null): Response
    {
        Gate::authorize('sale.order');
        $kind = $order?->kind ?? $this->kind($request);
        $order?->load(['items.product.units.unit', 'items.unit']);

        return Inertia::render('sales/order-form', [
            'kind' => $kind,
            'order' => $order,
            'options' => $this->options() + ['tagging' => Tagging::options()],
            'can_price' => $request->user()->can('product.update_price') || $request->user()->can('sale.discount'),
        ]);
    }

    public function store(Request $request, ?SalesOrder $order = null): RedirectResponse
    {
        Gate::authorize('sale.order');
        $kind = $order?->kind ?? $this->kind($request);
        $bid = CurrentBusiness::id();
        $data = $request->validate([
            'customer_id' => ['required', Rule::exists('customers', 'id')->where('business_id', $bid)],
            'warehouse_id' => ['required', Rule::exists('warehouses', 'id')->where('business_id', $bid)->where('is_transit', false)],
            'salesman_id' => ['nullable', Rule::exists('employees', 'id')->where('business_id', $bid)],
            'date' => ['required', 'date'],
            'valid_until' => ['nullable', 'date', 'after_or_equal:date'],
            'expected_date' => ['nullable', 'date'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'terms' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', Rule::exists('products', 'id')->where('business_id', $bid)],
            'items.*.unit_id' => ['nullable', 'integer'],
            'items.*.qty' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.discount' => ['nullable', 'numeric', 'min:0'],
            'items.*.tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ] + Tagging::rules(), ['customer_id.required' => 'Pilih pelanggan.', 'items.required' => 'Tambahkan barang.']);
        $doc = $this->service->save($kind, $data, $order);

        return redirect()->route('sales-orders.show', $doc)->with('success', ($kind === 'quotation' ? 'Penawaran ' : 'Sales Order ')."{$doc->number} disimpan.");
    }

    public function show(Request $request, SalesOrder $order): Response
    {
        Gate::authorize('sale.view');
        $order->load(['items.product:id,sku,name', 'items.unit:id,code', 'customer', 'warehouse:id,name', 'salesman:id,name', 'quotation:id,number', 'orders:id,number,quotation_id',
            'deliveries' => fn ($q) => $q->latest('id'), 'deliveries.sale:id,number', 'creator:id,name']);
        $u = $request->user();
        $open = in_array($order->status, ['open', 'partial'], true);

        return Inertia::render('sales/order-show', [
            'order' => array_merge($order->toArray(), $order->taggingSummary(), ['status_label' => $order->statusLabel(),
                'deliveries' => $order->deliveries->map(fn (Delivery $d) => ['id' => $d->id, 'number' => $d->number, 'date' => $d->date, 'status' => $d->status,
                    'status_label' => Delivery::STATUSES[$d->status], 'sale' => $d->sale?->only(['id', 'number'])])]),
            'warehouses' => Warehouse::where('is_transit', false)->orderByDesc('is_default')->orderBy('name')->get(['id', 'name'])->map(fn ($w) => ['value' => (string) $w->id, 'label' => $w->name]),
            'can' => [
                'edit' => $u->can('sale.order') && in_array($order->status, ['draft', 'sent', 'pending'], true) || ($u->can('sale.order') && $order->status === 'open' && $order->items->every(fn ($i) => Dec::isZero($i->delivered_qty))),
                'send' => $u->can('sale.order') && $order->kind === 'quotation' && $order->status === 'draft',
                'convert' => $u->can('sale.order') && $order->kind === 'quotation' && in_array($order->status, ['draft', 'sent'], true),
                'reject' => $u->can('sale.order') && $order->kind === 'quotation' && in_array($order->status, ['draft', 'sent'], true),
                'deliver' => $u->can('sale.order') && $order->kind === 'order' && $open,
                'cancel' => ($u->can('sale.order') || $u->can('sale.approve')) && $order->kind === 'order' && ($open || $order->status === 'pending'),
                'approve' => $u->can('sale.approve') && $order->status === 'pending',
            ],
        ]);
    }

    public function action(Request $request, SalesOrder $order, string $action): RedirectResponse
    {
        if ($action === 'approve') {
            Gate::authorize('sale.approve');
            $this->service->approveOrder($order);

            return back()->with('success', 'Sales Order disetujui; barang sudah bisa dikirim.');
        }
        Gate::authorize($action === 'cancel' && $order->status === 'pending' && $request->user()->can('sale.approve') ? 'sale.approve' : 'sale.order');
        $reason = in_array($action, ['reject', 'cancel'], true)
            ? $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']], ['reason.required' => 'Isi alasannya.'])['reason'] : null;

        return match ($action) {
            'send' => tap(back(), fn () => $this->service->setQuotationStatus($order, 'sent'))->with('success', 'Penawaran ditandai terkirim ke pelanggan.'),
            'reject' => tap(back(), fn () => $this->service->setQuotationStatus($order, 'rejected', $reason))->with('success', 'Penawaran ditandai ditolak.'),
            'convert' => ($so = $this->service->convertToOrder($order)) ? redirect()->route('sales-orders.show', $so)->with('success', "Sales Order {$so->number} dibuat dari penawaran.") : back(),
            'cancel' => tap(back(), fn () => $this->service->cancelOrder($order, $reason))->with('success', 'Sales Order dibatalkan / ditutup.'),
            default => abort(404),
        };
    }

    public function deliver(Request $request, SalesOrder $order): RedirectResponse
    {
        Gate::authorize('sale.order');
        $data = $request->validate([
            'date' => ['required', 'date', 'before_or_equal:'.now()->addDay()->toDateString()],
            'warehouse_id' => ['nullable', Rule::exists('warehouses', 'id')->where('business_id', CurrentBusiness::id())->where('is_transit', false)],
            'ship_to' => ['nullable', 'string', 'max:255'], 'courier' => ['nullable', 'string', 'max:60'], 'tracking_number' => ['nullable', 'string', 'max:80'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'], 'items.*.sales_order_item_id' => ['required', 'integer'], 'items.*.qty' => ['nullable', 'numeric', 'min:0'],
        ]);
        $d = $this->service->deliver($order, $data);

        return redirect()->route('deliveries.show', $d)->with('success', "Pengiriman {$d->number} dicatat. Stok sudah dikurangi.");
    }

    // ───────────────────────────── Pengiriman ─────────────────────────────

    public function deliveries(Request $request): Response
    {
        Gate::authorize('sale.view');
        $f = array_merge(['q' => '', 'status' => ''], array_filter($request->only(['q', 'status'])));

        return Inertia::render('sales/deliveries', [
            'rows' => Delivery::with(['customer:id,name', 'order:id,number', 'sale:id,number'])
                ->when($f['q'], fn ($w, $q) => $w->where(fn ($s) => $s->where('number', 'like', "%{$q}%")->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$q}%"))))
                ->when($f['status'], fn ($w, $v) => $w->where('status', $v))
                ->latest('date')->latest('id')->paginate(25)->withQueryString()
                ->through(fn (Delivery $d) => ['id' => $d->id, 'number' => $d->number, 'date' => $d->date, 'customer' => $d->customer?->name, 'order' => $d->order?->number,
                    'sale' => $d->sale?->number, 'status' => $d->status, 'status_label' => Delivery::STATUSES[$d->status], 'tracking_number' => $d->tracking_number]),
            'filters' => $f,
            'statuses' => collect(Delivery::STATUSES)->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
        ]);
    }

    public function showDelivery(Request $request, Delivery $delivery): Response
    {
        Gate::authorize('sale.view');
        $delivery->load(['items.product:id,sku,name', 'items.unit:id,code', 'items.orderItem:id,unit_price,discount,qty,tax_rate', 'customer', 'warehouse:id,name', 'order:id,number', 'sale:id,number', 'creator:id,name']);
        $u = $request->user();

        return Inertia::render('sales/delivery-show', [
            'delivery' => array_merge($delivery->toArray(), ['status_label' => Delivery::STATUSES[$delivery->status],
                'cost_amount' => $u->can('product.view_cost') ? $delivery->cost_amount : null]),
            'payment_methods' => PaymentMethod::where('is_active', true)->get(['id', 'name', 'type'])->map(fn ($m) => ['value' => (string) $m->id, 'label' => $m->name, 'type' => $m->type]),
            'can' => ['invoice' => $delivery->status === 'posted' && $u->can('sale.create'), 'void' => $delivery->status === 'posted' && $u->can('sale.void')],
        ]);
    }

    public function invoiceDelivery(Request $request, Delivery $delivery): RedirectResponse
    {
        Gate::authorize('sale.create');
        $data = $request->validate(['date' => ['nullable', 'date'], 'due_date' => ['nullable', 'date'], 'notes' => ['nullable', 'string', 'max:500'],
            'payments' => ['nullable', 'array'], 'payments.*.payment_method_id' => ['required', 'integer'], 'payments.*.amount' => ['required', 'numeric', 'min:0'],
            'payments.*.reference' => ['nullable', 'string', 'max:100']]);
        $sale = $this->service->invoice($delivery, $data);

        return redirect()->route('sales.show', $sale)->with('success', "Faktur {$sale->number} dibuat dari {$delivery->number}.");
    }

    public function voidDelivery(Request $request, Delivery $delivery): RedirectResponse
    {
        Gate::authorize('sale.void');
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']])['reason'];
        $this->service->voidDelivery($delivery, $reason);

        return back()->with('success', 'Pengiriman dibatalkan; stok dikembalikan.');
    }

    public function print(Request $request, string $type, int $id)
    {
        Gate::authorize('sale.view');
        $doc = $type === 'delivery'
            ? Delivery::with(['items.product:id,sku,name', 'items.unit:id,code', 'customer', 'order:id,number', 'warehouse:id,name'])->findOrFail($id)
            : SalesOrder::with(['items.product:id,sku,name', 'items.unit:id,code', 'customer', 'salesman:id,name'])->findOrFail($id);

        return view('print.sales-document', ['type' => $type === 'delivery' ? 'delivery' : $doc->kind, 'doc' => $doc, 'business' => Business::find(CurrentBusiness::id())]);
    }

    private function options(): array
    {
        $opt = fn ($rows) => $rows->map(fn ($r) => ['value' => (string) $r->id, 'label' => $r->name])->values();

        return [
            'customers' => $opt(Customer::where('is_active', true)->orderBy('name')->get(['id', 'name'])),
            'warehouses' => $opt(Warehouse::where('is_transit', false)->where('is_active', true)->orderByDesc('is_default')->orderBy('name')->get(['id', 'name'])),
            'salesmen' => $opt(Employee::orderBy('name')->get(['id', 'name'])),
        ];
    }
}
