<?php

namespace App\Http\Controllers\Purchasing;

use App\Domain\Purchasing\PurchaseRequestService;
use App\Domain\Support\CurrentBusiness;
use App\Http\Controllers\Controller;
use App\Models\PurchaseRequest;
use App\Models\Supplier;
use App\Models\Warehouse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Permintaan pembelian → persetujuan → PO. */
class PurchaseRequestController extends Controller
{
    public function __construct(private PurchaseRequestService $service) {}

    public function index(Request $request): Response
    {
        Gate::authorize('purchase.view');
        $f = array_merge(['q' => '', 'status' => ''], array_filter($request->only(['q', 'status'])));

        return Inertia::render('purchases/requests', [
            'rows' => PurchaseRequest::with(['warehouse:id,name', 'creator:id,name'])->withCount('items')
                ->when($f['q'], fn ($w, $q) => $w->where('number', 'like', "%{$q}%"))->when($f['status'], fn ($w, $v) => $w->where('status', $v))
                ->latest('date')->latest('id')->paginate(25)->withQueryString()
                ->through(fn (PurchaseRequest $r) => ['id' => $r->id, 'number' => $r->number, 'date' => $r->date, 'needed_date' => $r->needed_date, 'warehouse' => $r->warehouse?->name,
                    'items_count' => $r->items_count, 'creator' => $r->creator?->name, 'status' => $r->status, 'status_label' => PurchaseRequest::STATUSES[$r->status]]),
            'filters' => $f,
            'statuses' => collect(PurchaseRequest::STATUSES)->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
            'can' => ['create' => $request->user()->can('purchase.request')],
        ]);
    }

    public function form(Request $request, ?PurchaseRequest $purchaseRequest = null): Response
    {
        Gate::authorize('purchase.request');
        $purchaseRequest?->load(['items.product.units.unit', 'items.unit']);

        return Inertia::render('purchases/request-form', ['request' => $purchaseRequest, 'options' => $this->options()]);
    }

    public function store(Request $request, ?PurchaseRequest $purchaseRequest = null): RedirectResponse
    {
        Gate::authorize('purchase.request');
        $bid = CurrentBusiness::id();
        $data = $request->validate([
            'date' => ['required', 'date'], 'needed_date' => ['nullable', 'date', 'after_or_equal:date'],
            'warehouse_id' => ['required', Rule::exists('warehouses', 'id')->where('business_id', $bid)->where('is_transit', false)],
            'notes' => ['nullable', 'string', 'max:1000'], 'submit' => ['boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', Rule::exists('products', 'id')->where('business_id', $bid)],
            'items.*.unit_id' => ['nullable', 'integer'], 'items.*.qty' => ['required', 'numeric', 'gt:0'],
            'items.*.supplier_id' => ['nullable', Rule::exists('suppliers', 'id')->where('business_id', $bid)],
            'items.*.notes' => ['nullable', 'string', 'max:191'],
        ], ['items.required' => 'Tambahkan barang yang dibutuhkan.']);
        $pr = $this->service->save($data, $purchaseRequest);

        return redirect()->route('purchase-requests.show', $pr)->with('success', "Permintaan {$pr->number} ".($pr->status === 'submitted' ? 'diajukan.' : 'disimpan.'));
    }

    public function show(Request $request, PurchaseRequest $purchaseRequest): Response
    {
        Gate::authorize('purchase.view');
        $purchaseRequest->load(['items.product:id,sku,name,last_purchase_price,current_cost', 'items.unit:id,code', 'items.supplier:id,name', 'warehouse:id,name',
            'creator:id,name', 'approver:id,name', 'orders:id,number,purchase_request_id,supplier_id,status,total', 'orders.supplier:id,name']);
        $u = $request->user();
        $s = $purchaseRequest->status;

        return Inertia::render('purchases/request-show', [
            'request' => array_merge($purchaseRequest->toArray(), ['status_label' => PurchaseRequest::STATUSES[$s]]),
            'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($r) => ['value' => (string) $r->id, 'label' => $r->name]),
            'can' => [
                'edit' => $u->can('purchase.request') && in_array($s, ['draft', 'rejected'], true),
                'submit' => $u->can('purchase.request') && $s === 'draft',
                'approve' => $u->can('purchase.approve') && $s === 'submitted',
                'cancel' => $u->can('purchase.request') && in_array($s, ['draft', 'submitted', 'approved'], true),
                'convert' => $u->can('purchase.create') && in_array($s, ['approved', 'partial'], true),
            ],
        ]);
    }

    public function action(Request $request, PurchaseRequest $purchaseRequest, string $action): RedirectResponse
    {
        abort_unless(in_array($action, ['submit', 'approve', 'reject', 'cancel', 'convert'], true), 404);
        Gate::authorize(match ($action) {
            'approve', 'reject' => 'purchase.approve', 'convert' => 'purchase.create', default => 'purchase.request'
        });
        if ($action === 'convert') {
            $supplier = $request->validate(['supplier_id' => ['nullable', Rule::exists('suppliers', 'id')->where('business_id', CurrentBusiness::id())]])['supplier_id'] ?? null;
            $orders = $this->service->toPurchaseOrders($purchaseRequest, $supplier ? (int) $supplier : null);

            return count($orders) === 1
                ? redirect()->route('purchases.orders.show', $orders[0])->with('success', "PO {$orders[0]->number} dibuat (draft). Periksa harga lalu setujui.")
                : back()->with('success', count($orders).' PO dibuat: '.implode(', ', array_map(fn ($o) => $o->number, $orders)).'.');
        }
        $reason = $action === 'reject' ? $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']])['reason'] : null;
        $this->service->decide($purchaseRequest, $action, $reason);

        return back()->with('success', 'Status permintaan diperbarui.');
    }

    private function options(): array
    {
        return [
            'warehouses' => Warehouse::where('is_transit', false)->orderByDesc('is_default')->orderBy('name')->get(['id', 'name'])->map(fn ($r) => ['value' => (string) $r->id, 'label' => $r->name]),
            'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($r) => ['value' => (string) $r->id, 'label' => $r->name]),
        ];
    }
}
