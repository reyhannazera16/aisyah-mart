<?php

namespace App\Http\Controllers\Inventory;

use App\Domain\Inventory\ProductionService;
use App\Domain\Support\CurrentBusiness;
use App\Domain\Support\Dec;
use App\Http\Controllers\Controller;
use App\Models\Bom;
use App\Models\Production;
use App\Models\Warehouse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Resep (BOM) & produksi. */
class ProductionController extends Controller
{
    public function __construct(private ProductionService $service) {}

    public function boms(Request $request): Response
    {
        Gate::authorize('production.view');
        $canCost = $request->user()->can('product.view_cost');

        return Inertia::render('production/boms', [
            'boms' => Bom::with(['product:id,sku,name,base_unit_id', 'product.baseUnit:id,code', 'items.product:id,sku,name,current_cost,base_unit_id', 'items.product.baseUnit:id,code'])
                ->orderBy('name')->get()->map(fn (Bom $b) => [
                    'id' => $b->id, 'code' => $b->code, 'name' => $b->name, 'is_active' => $b->is_active, 'output_qty' => $b->output_qty, 'overhead_cost' => $b->overhead_cost, 'notes' => $b->notes,
                    'product' => ['id' => $b->product_id, 'name' => $b->product?->name, 'sku' => $b->product?->sku, 'unit' => $b->product?->baseUnit?->code],
                    'items' => $b->items->map(fn ($i) => ['product_id' => $i->product_id, 'name' => $i->product?->name, 'sku' => $i->product?->sku, 'unit' => $i->product?->baseUnit?->code, 'qty' => $i->qty]),
                    // perkiraan HPP per unit dari HPP bahan saat ini
                    'estimated_unit_cost' => $canCost ? Dec::div(Dec::add(Dec::sum($b->items->map(fn ($i) => Dec::mul($i->qty, $i->product?->current_cost ?? 0, 4))->all(), 4), $b->overhead_cost, 4), $b->output_qty, 2) : null,
                ]),
            'can' => ['manage' => $request->user()->can('production.manage')],
        ]);
    }

    public function saveBom(Request $request, ?Bom $bom = null): RedirectResponse
    {
        Gate::authorize('production.manage');
        $bid = CurrentBusiness::id();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:191'],
            'product_id' => ['required', Rule::exists('products', 'id')->where('business_id', $bid)],
            'output_qty' => ['required', 'numeric', 'gt:0'], 'overhead_cost' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:1000'], 'is_active' => ['boolean'],
            'items' => ['required', 'array', 'min:1'], 'items.*.product_id' => ['required', Rule::exists('products', 'id')->where('business_id', $bid)],
            'items.*.qty' => ['required', 'numeric', 'gt:0'],
        ], ['items.required' => 'Tambahkan bahan resep.']);
        $b = $this->service->saveBom($data, $bom);

        return back()->with('success', "Resep {$b->name} disimpan.");
    }

    public function index(Request $request): Response
    {
        Gate::authorize('production.view');
        $f = array_merge(['status' => ''], array_filter($request->only(['status'])));
        $canCost = $request->user()->can('product.view_cost');

        return Inertia::render('production/index', [
            'rows' => Production::with(['product:id,name', 'warehouse:id,name', 'bom:id,name'])->when($f['status'], fn ($w, $v) => $w->where('status', $v))
                ->latest('date')->latest('id')->paginate(25)->withQueryString()
                ->through(fn (Production $p) => ['id' => $p->id, 'number' => $p->number, 'date' => $p->date, 'bom' => $p->bom?->name, 'product' => $p->product?->name,
                    'output_qty' => $p->output_qty, 'warehouse' => $p->warehouse?->name, 'total_cost' => $canCost ? $p->total_cost : null,
                    'unit_cost' => $canCost ? $p->unit_cost : null, 'status' => $p->status, 'status_label' => Production::STATUSES[$p->status]]),
            'filters' => $f,
            'boms' => Bom::where('is_active', true)->with('product:id,name')->orderBy('name')->get()->map(fn ($b) => ['value' => (string) $b->id, 'label' => "{$b->name} → {$b->product?->name} (".rtrim(rtrim((string) $b->output_qty, '0'), '.').'/resep)']),
            'warehouses' => Warehouse::where('is_transit', false)->orderByDesc('is_default')->orderBy('name')->get(['id', 'name'])->map(fn ($w) => ['value' => (string) $w->id, 'label' => $w->name]),
            'can' => ['manage' => $request->user()->can('production.manage')],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('production.manage');
        $bid = CurrentBusiness::id();
        $data = $request->validate([
            'bom_id' => ['required', Rule::exists('boms', 'id')->where('business_id', $bid)],
            'warehouse_id' => ['required', Rule::exists('warehouses', 'id')->where('business_id', $bid)->where('is_transit', false)],
            'date' => ['required', 'date', 'before_or_equal:'.now()->addDay()->toDateString()],
            'batches' => ['required', 'numeric', 'gt:0'], 'notes' => ['nullable', 'string', 'max:1000'], 'post' => ['boolean'],
        ]);
        $p = $this->service->create($data);

        return redirect()->route('productions.show', $p)->with('success', $p->status === 'posted' ? "Produksi {$p->number} selesai; stok bahan & barang jadi diperbarui." : "Produksi {$p->number} disimpan sebagai draft.");
    }

    public function show(Request $request, Production $production): Response
    {
        Gate::authorize('production.view');
        $production->load(['items.product:id,sku,name,base_unit_id', 'items.product.baseUnit:id,code', 'product:id,sku,name', 'warehouse:id,name', 'bom:id,name,code', 'creator:id,name']);
        $canCost = $request->user()->can('product.view_cost');
        $data = $production->toArray();
        if (! $canCost) {
            foreach (['material_cost', 'overhead_cost', 'total_cost', 'unit_cost'] as $k) {
                $data[$k] = null;
            }
            $data['items'] = array_map(fn ($i) => array_merge($i, ['cost' => null]), $data['items']);
        }

        return Inertia::render('production/show', [
            'production' => $data + ['status_label' => Production::STATUSES[$production->status]],
            'can' => ['post' => $production->status === 'draft' && $request->user()->can('production.manage'),
                'void' => $production->status !== 'void' && $request->user()->can('production.manage')],
        ]);
    }

    public function action(Request $request, Production $production, string $action): RedirectResponse
    {
        Gate::authorize('production.manage');
        if ($action === 'post') {
            $this->service->post($production);

            return back()->with('success', 'Produksi selesai; stok diperbarui.');
        }
        abort_unless($action === 'void', 404);
        $this->service->void($production, $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']])['reason']);

        return back()->with('success', 'Produksi dibatalkan.');
    }
}
