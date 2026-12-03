<?php

namespace App\Http\Controllers\Purchasing;

use App\Domain\Purchasing\ConsignmentService;
use App\Domain\Support\CurrentBusiness;
use App\Http\Controllers\Controller;
use App\Models\Consignment;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\Warehouse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Konsinyasi: terima titipan, retur titipan, setoran penjualan titipan. */
class ConsignmentController extends Controller
{
    public function __construct(private ConsignmentService $service) {}

    public function index(Request $request): Response
    {
        Gate::authorize('purchase.view');
        $f = array_merge(['type' => '', 'supplier_id' => '', 'from' => now()->startOfMonth()->toDateString(), 'to' => now()->toDateString()],
            array_filter($request->only(['type', 'supplier_id', 'from', 'to'])));
        $supplier = $f['supplier_id'] ? Supplier::find($f['supplier_id']) : null;

        return Inertia::render('purchases/consignments', [
            'rows' => Consignment::with(['supplier:id,name', 'warehouse:id,name', 'invoice:id,number,balance_due'])
                ->when($f['type'], fn ($w, $v) => $w->where('type', $v))->when($f['supplier_id'], fn ($w, $v) => $w->where('supplier_id', $v))
                ->latest('date')->latest('id')->paginate(25)->withQueryString()
                ->through(fn (Consignment $c) => ['id' => $c->id, 'number' => $c->number, 'type' => $c->type, 'type_label' => Consignment::TYPES[$c->type], 'date' => $c->date,
                    'supplier' => $c->supplier?->name, 'warehouse' => $c->warehouse?->name, 'total' => $c->total, 'period_from' => $c->period_from, 'period_to' => $c->period_to,
                    'invoice' => $c->invoice ? ['id' => $c->invoice->id, 'number' => $c->invoice->number, 'balance_due' => $c->invoice->balance_due] : null]),
            // stok titipan per supplier (masih di toko)
            'stock' => Product::whereNotNull('consignor_id')->with('consignor:id,name')->where('stock_qty', '>', 0)->orderBy('name')->limit(300)
                ->get(['id', 'sku', 'name', 'consignor_id', 'stock_qty', 'stock_value'])
                ->map(fn ($p) => ['id' => $p->id, 'sku' => $p->sku, 'name' => $p->name, 'supplier' => $p->consignor?->name, 'qty' => $p->stock_qty, 'value' => $p->stock_value]),
            'sold' => $supplier ? $this->service->sold($supplier, $f['from'], $f['to']) : [],
            'filters' => $f,
            'options' => [
                'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($r) => ['value' => (string) $r->id, 'label' => $r->name]),
                'warehouses' => Warehouse::where('is_transit', false)->orderByDesc('is_default')->orderBy('name')->get(['id', 'name'])->map(fn ($r) => ['value' => (string) $r->id, 'label' => $r->name]),
                'types' => collect(Consignment::TYPES)->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
            ],
            'can' => ['manage' => $request->user()->can('purchase.consignment')],
        ]);
    }

    public function store(Request $request, string $type): RedirectResponse
    {
        Gate::authorize('purchase.consignment');
        $bid = CurrentBusiness::id();
        if ($type === 'settlement') {
            $data = $request->validate(['supplier_id' => ['required', Rule::exists('suppliers', 'id')->where('business_id', $bid)],
                'from' => ['required', 'date'], 'to' => ['required', 'date', 'after_or_equal:from'], 'date' => ['required', 'date']]);
            $c = $this->service->settle(Supplier::findOrFail($data['supplier_id']), $data['from'], $data['to'], $data['date']);

            return redirect()->route('purchases.invoices.show', $c->purchase_invoice_id)->with('success', "Setoran {$c->number} dibuat sebagai faktur hutang ke supplier.");
        }
        abort_unless(in_array($type, ['receipt', 'return'], true), 404);
        $data = $request->validate([
            'supplier_id' => ['required', Rule::exists('suppliers', 'id')->where('business_id', $bid)],
            'warehouse_id' => ['required', Rule::exists('warehouses', 'id')->where('business_id', $bid)->where('is_transit', false)],
            'date' => ['required', 'date', 'before_or_equal:'.now()->addDay()->toDateString()], 'notes' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1'], 'items.*.product_id' => ['required', Rule::exists('products', 'id')->where('business_id', $bid)->where('track_stock', true)],
            'items.*.qty' => ['required', 'numeric', 'gt:0'], 'items.*.unit_cost' => [$type === 'receipt' ? 'required' : 'nullable', 'numeric', 'min:0'],
        ], ['items.required' => 'Tambahkan barang.', 'items.*.unit_cost.required' => 'Isi harga titip.']);
        $c = $type === 'receipt' ? $this->service->receive($data) : $this->service->returnGoods($data);

        return back()->with('success', ($type === 'receipt' ? 'Titipan ' : 'Retur titipan ')."{$c->number} dicatat.");
    }
}
