<?php

namespace App\Http\Controllers\Inventory;

use App\Domain\Inventory\StockOpnameService;
use App\Domain\Support\CurrentBusiness;
use App\Http\Controllers\Controller;
use App\Models\ProductCategory;
use App\Models\StockOpname;
use App\Models\Warehouse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class StockOpnameController extends Controller
{
    public function __construct(private StockOpnameService $service) {}

    public function index(Request $request): Response
    {
        Gate::authorize('inventory.view');
        $status = (string) $request->query('status', '');
        $rows = StockOpname::with(['warehouse:id,name', 'creator:id,name', 'approver:id,name'])->withCount('items')
            ->when($status, fn ($w) => $w->where('status', $status))
            ->latest('id')->paginate(20)->withQueryString()
            ->through(fn (StockOpname $o) => ['id' => $o->id, 'number' => $o->number, 'date' => $o->date, 'warehouse' => $o->warehouse?->name, 'items_count' => $o->items_count,
                'status' => $o->status, 'status_label' => StockOpname::STATUSES[$o->status], 'total_difference_value' => $request->user()->can('product.view_cost') ? $o->total_difference_value : null,
                'creator' => $o->creator?->name, 'approver' => $o->approver?->name]);

        return Inertia::render('inventory/opnames/index', [
            'opnames' => $rows,
            'filters' => ['status' => $status],
            'statuses' => collect(StockOpname::STATUSES)->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
            'warehouses' => Warehouse::where('is_active', true)->where('is_transit', false)->orderBy('name')->get(['id', 'name'])->map(fn ($w) => ['value' => (string) $w->id, 'label' => $w->name]),
            'categories' => ProductCategory::orderBy('name')->get(['id', 'name'])->map(fn ($c) => ['value' => (string) $c->id, 'label' => $c->name]),
            'can' => ['create' => $request->user()->can('inventory.opname')],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('inventory.opname');
        $bid = CurrentBusiness::id();
        $data = $request->validate([
            'warehouse_id' => ['required', Rule::exists('warehouses', 'id')->where('business_id', $bid)->where('is_transit', false)],
            'date' => ['required', 'date'],
            'category_id' => ['nullable', Rule::exists('product_categories', 'id')->where('business_id', $bid)],
            'only_with_stock' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $o = $this->service->create($data);

        return redirect()->route('inventory.opnames.show', $o)->with('success', "{$o->number} dibuat. Stok sistem sudah dicatat; silakan isi hasil hitung fisik.");
    }

    public function show(Request $request, StockOpname $opname): Response
    {
        Gate::authorize('inventory.view');
        $canCost = $request->user()->can('product.view_cost');
        $opname->load(['items.product:id,sku,name,base_unit_id,rack_location', 'items.product.baseUnit:id,code', 'warehouse:id,name', 'creator:id,name', 'submitter:id,name', 'approver:id,name']);

        return Inertia::render('inventory/opnames/show', [
            'opname' => array_merge($opname->toArray(), [
                'status_label' => StockOpname::STATUSES[$opname->status],
                'total_difference_value' => $canCost ? $opname->total_difference_value : null,
                'items' => $opname->items->map(fn ($i) => [
                    'id' => $i->id, 'product_id' => $i->product_id, 'sku' => $i->product?->sku, 'name' => $i->product?->name, 'unit' => $i->product?->baseUnit?->code,
                    'rack' => $i->product?->rack_location, 'system_qty' => $i->system_qty, 'physical_qty' => $i->physical_qty, 'difference' => $i->difference,
                    'unit_cost' => $canCost ? $i->unit_cost : null, 'difference_value' => $canCost ? $i->difference_value : null, 'notes' => $i->notes,
                ]),
            ]),
            'can' => [
                'count' => $opname->status === 'draft' && $request->user()->can('inventory.opname'),
                'approve' => $opname->status === 'submitted' && $request->user()->can('inventory.opname_approve'),
                'delete' => $opname->status === 'draft' && $request->user()->can('inventory.opname'),
                'view_cost' => $canCost,
            ],
        ]);
    }

    public function saveCounts(Request $request, StockOpname $opname): RedirectResponse
    {
        Gate::authorize('inventory.opname');
        $data = $request->validate([
            'counts' => ['required', 'array'],
            'counts.*.physical_qty' => ['nullable', 'numeric', 'min:0'],
            'counts.*.notes' => ['nullable', 'string', 'max:255'],
            'submit' => ['boolean'],
        ], ['counts.*.physical_qty.min' => 'Stok fisik tidak boleh minus.']);
        $this->service->saveCounts($opname, $data['counts']);
        if ($request->boolean('submit')) {
            $o = $this->service->submit($opname);

            return back()->with('success', $o->status === 'approved' ? 'Opname diposting. Stok sudah disesuaikan.' : 'Opname diajukan untuk disetujui.');
        }

        return back()->with('success', 'Hasil hitung disimpan.');
    }

    public function approve(StockOpname $opname): RedirectResponse
    {
        Gate::authorize('inventory.opname_approve');
        $this->service->approve($opname);

        return back()->with('success', 'Opname disetujui. Selisih stok sudah diposting ke kartu stok.');
    }

    public function reject(Request $request, StockOpname $opname): RedirectResponse
    {
        Gate::authorize('inventory.opname_approve');
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']], ['reason.required' => 'Alasan wajib diisi.'])['reason'];
        $this->service->reject($opname, $reason);

        return back()->with('success', 'Opname dikembalikan untuk dihitung ulang.');
    }

    public function destroy(StockOpname $opname): RedirectResponse
    {
        Gate::authorize('inventory.opname');
        if ($opname->status !== 'draft') {
            return back()->with('error', 'Hanya opname yang masih dihitung yang dapat dihapus.');
        }
        $opname->delete();

        return redirect()->route('inventory.opnames.index')->with('success', 'Opname dihapus.');
    }
}
