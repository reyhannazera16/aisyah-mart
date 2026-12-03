<?php

namespace App\Http\Controllers\Inventory;

use App\Domain\Support\Dec;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductCostHistory;
use App\Models\StockDocument;
use App\Models\StockMovement;
use App\Models\StockOpname;
use App\Models\StockTransfer;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class InventoryController extends Controller
{
    /** Saldo stok per produk (semua gudang atau gudang tertentu) + nilai persediaan. */
    public function stock(Request $request): Response
    {
        Gate::authorize('inventory.view');
        $canCost = $request->user()->can('product.view_cost');
        $f = array_merge(['q' => '', 'warehouse_id' => '', 'category_id' => '', 'status' => ''], $request->only(['q', 'warehouse_id', 'category_id', 'status']));
        $wh = $f['warehouse_id'];

        $qtyExpr = $wh ? 'COALESCE(ws.qty, 0)' : 'products.stock_qty';
        $minExpr = $wh ? 'GREATEST(COALESCE(ws.min_stock, 0), products.min_stock)' : 'products.min_stock';
        $query = $this->stockable()
            ->when($wh, fn ($q) => $q->leftJoin('warehouse_stocks as ws', fn ($j) => $j->on('ws.product_id', '=', 'products.id')->where('ws.warehouse_id', $wh)))
            ->select('products.*')->selectRaw("{$qtyExpr} as qty_view, {$minExpr} as min_view")
            ->with(['baseUnit:id,code', 'category:id,name'])
            ->when($f['q'], fn ($q, $s) => $q->where(fn ($w) => $w->where('products.name', 'like', "%{$s}%")->orWhere('products.sku', 'like', "%{$s}%")
                ->orWhereHas('units', fn ($u) => $u->where('barcode', $s))))
            ->when($f['category_id'], fn ($q, $v) => $q->where('products.category_id', $v))
            ->when($f['status'] === 'low', fn ($q) => $q->whereRaw("{$qtyExpr} > 0 AND {$minExpr} > 0 AND {$qtyExpr} <= {$minExpr}"))
            ->when($f['status'] === 'empty', fn ($q) => $q->whereRaw("{$qtyExpr} <= 0"))
            ->when($f['status'] === 'available', fn ($q) => $q->whereRaw("{$qtyExpr} > 0"));

        $summaryBase = $this->stockable()->when($wh, fn ($q) => $q->leftJoin('warehouse_stocks as ws', fn ($j) => $j->on('ws.product_id', '=', 'products.id')->where('ws.warehouse_id', $wh)));
        $summary = [
            'products' => (clone $summaryBase)->count(),
            'value' => $canCost ? (string) (clone $summaryBase)->sum(DB::raw($wh ? 'COALESCE(ws.qty,0) * products.current_cost' : 'products.stock_value')) : null,
            'low' => (clone $summaryBase)->whereRaw("{$qtyExpr} > 0 AND {$minExpr} > 0 AND {$qtyExpr} <= {$minExpr}")->count(),
            'empty' => (clone $summaryBase)->whereRaw("{$qtyExpr} <= 0")->count(),
        ];

        $perWarehouse = [];
        $rows = $query->orderBy('products.name')->paginate(30)->withQueryString();
        if (! $wh) {
            DB::table('warehouse_stocks')->join('warehouses', 'warehouses.id', '=', 'warehouse_stocks.warehouse_id')
                ->whereIn('product_id', $rows->pluck('id'))->where('qty', '!=', 0)
                ->get(['product_id', 'warehouses.name', 'qty', 'warehouses.is_transit'])
                ->each(function ($r) use (&$perWarehouse) {
                    $perWarehouse[$r->product_id][] = ['name' => $r->is_transit ? 'Dalam perjalanan' : $r->name, 'qty' => $r->qty];
                });
        }

        return Inertia::render('inventory/stock', [
            'rows' => $rows->through(fn (Product $p) => [
                'id' => $p->id, 'sku' => $p->sku, 'name' => $p->name, 'category' => $p->category?->name, 'unit' => $p->baseUnit?->code,
                'qty' => Dec::round($p->qty_view, 4), 'min_stock' => Dec::round($p->min_view, 4),
                'cost' => $canCost ? $p->current_cost : null,
                'value' => $canCost ? ($wh ? Dec::mul($p->qty_view, $p->current_cost, 2) : $p->stock_value) : null,
                'warehouses' => $perWarehouse[$p->id] ?? [],
            ]),
            'summary' => $summary,
            'filters' => $f,
            'options' => $this->options(),
            'can' => ['view_cost' => $canCost, 'stock_in' => $request->user()->can('inventory.stock_in'), 'opname' => $request->user()->can('inventory.opname')],
        ]);
    }

    /** Kartu stok: histori masuk/keluar & saldo per produk. */
    public function card(Request $request, Product $product): Response
    {
        Gate::authorize('inventory.view');
        $canCost = $request->user()->can('product.view_cost');
        $f = array_merge(['warehouse_id' => '', 'from' => now()->subDays(29)->toDateString(), 'to' => now()->toDateString()], array_filter($request->only(['warehouse_id', 'from', 'to'])));
        $wh = $f['warehouse_id'];
        $from = Carbon::parse($f['from'])->startOfDay();
        $to = Carbon::parse($f['to'])->endOfDay();

        $base = StockMovement::where('product_id', $product->id)
            ->when($wh, fn ($q) => $q->where('warehouse_id', $wh), fn ($q) => $q->where('affects_cost', true)); // semua gudang: perpindahan internal tidak mengubah saldo total

        $opening = (clone $base)->where('date', '<', $from)->orderByDesc('date')->orderByDesc('id')->first();
        $openingQty = $opening ? ($wh ? $opening->warehouse_qty_after : $opening->product_qty_after) : '0';

        $movements = (clone $base)->whereBetween('date', [$from, $to])->with(['creator:id,name', 'warehouse:id,name,is_transit'])
            ->orderBy('date')->orderBy('id')->paginate(50)->withQueryString();

        $totals = (clone $base)->whereBetween('date', [$from, $to])
            ->selectRaw("SUM(CASE WHEN direction='in' THEN qty ELSE 0 END) as qty_in, SUM(CASE WHEN direction='out' THEN qty ELSE 0 END) as qty_out")
            ->selectRaw("SUM(CASE WHEN direction='in' THEN total_cost ELSE 0 END) as value_in, SUM(CASE WHEN direction='out' THEN total_cost ELSE 0 END) as value_out")
            ->first();

        $product->load('baseUnit:id,code');
        $warehouseStocks = DB::table('warehouse_stocks')->join('warehouses', 'warehouses.id', '=', 'warehouse_stocks.warehouse_id')
            ->where('product_id', $product->id)->where(fn ($q) => $q->where('warehouses.is_transit', false)->orWhere('qty', '!=', 0))
            ->orderBy('warehouses.name')->get(['warehouses.id', 'warehouses.name', 'warehouses.is_transit', 'qty']);

        return Inertia::render('inventory/card', [
            'product' => ['id' => $product->id, 'sku' => $product->sku, 'name' => $product->name, 'unit' => $product->baseUnit?->code,
                'stock_qty' => $product->stock_qty, 'current_cost' => $canCost ? $product->current_cost : null, 'stock_value' => $canCost ? $product->stock_value : null],
            'warehouse_stocks' => $warehouseStocks,
            'opening_qty' => $openingQty,
            'totals' => ['qty_in' => $totals->qty_in ?? 0, 'qty_out' => $totals->qty_out ?? 0, 'value_in' => $canCost ? ($totals->value_in ?? 0) : null, 'value_out' => $canCost ? ($totals->value_out ?? 0) : null],
            'movements' => $movements->through(fn (StockMovement $m) => [
                'id' => $m->id, 'date' => $m->date, 'type' => $m->type, 'type_label' => $m->typeLabel(), 'direction' => $m->direction,
                'reference_number' => $m->reference_number, 'reference_url' => $this->referenceUrl($m), 'reason' => $m->reason,
                'warehouse' => $m->warehouse?->is_transit ? 'Dalam perjalanan' : $m->warehouse?->name,
                'qty' => $m->qty, 'before' => $wh ? $m->warehouse_qty_before : Dec::sub($m->product_qty_after, $m->direction === 'in' ? $m->qty : Dec::neg($m->qty)),
                'after' => $wh ? $m->warehouse_qty_after : $m->product_qty_after,
                'unit_cost' => $canCost ? $m->unit_cost : null, 'total_cost' => $canCost ? $m->total_cost : null, 'avg_cost_after' => $canCost ? $m->avg_cost_after : null,
                'user' => $m->creator?->name, 'is_reversed' => $m->is_reversed, 'is_reversal' => (bool) $m->reversal_of_id,
            ]),
            'filters' => $f,
            'warehouses' => $this->options()['warehouses'],
            'can' => ['view_cost' => $canCost],
        ]);
    }

    /** Riwayat semua pergerakan stok (rekap keluar-masuk, riwayat penyesuaian). */
    public function movements(Request $request): Response
    {
        Gate::authorize('inventory.view');
        $canCost = $request->user()->can('product.view_cost');
        $f = array_merge(['q' => '', 'direction' => '', 'type' => '', 'warehouse_id' => '', 'from' => now()->subDays(6)->toDateString(), 'to' => now()->toDateString()],
            array_filter($request->only(['q', 'direction', 'type', 'warehouse_id', 'from', 'to'])));

        $query = StockMovement::with(['product:id,sku,name,base_unit_id', 'product.baseUnit:id,code', 'warehouse:id,name,is_transit', 'creator:id,name'])
            ->whereBetween('date', [Carbon::parse($f['from'])->startOfDay(), Carbon::parse($f['to'])->endOfDay()])
            ->when($f['q'], fn ($q, $s) => $q->where(fn ($w) => $w->where('reference_number', 'like', "%{$s}%")->orWhereHas('product', fn ($p) => $p->where('name', 'like', "%{$s}%")->orWhere('sku', $s))))
            ->when($f['direction'], fn ($q, $v) => $q->where('direction', $v))
            ->when($f['type'], fn ($q, $v) => $q->where('type', $v))
            ->when($f['warehouse_id'], fn ($q, $v) => $q->where('warehouse_id', $v));

        $sum = (clone $query)->toBase()->selectRaw("SUM(CASE WHEN direction='in' AND affects_cost=1 THEN total_cost ELSE 0 END) as value_in, SUM(CASE WHEN direction='out' AND affects_cost=1 THEN total_cost ELSE 0 END) as value_out, COUNT(*) as cnt")->first();

        return Inertia::render('inventory/movements', [
            'movements' => $query->latest('date')->latest('id')->paginate(40)->withQueryString()->through(fn (StockMovement $m) => [
                'id' => $m->id, 'date' => $m->date, 'product_id' => $m->product_id, 'product' => $m->product?->name, 'sku' => $m->product?->sku, 'unit' => $m->product?->baseUnit?->code,
                'warehouse' => $m->warehouse?->is_transit ? 'Dalam perjalanan' : $m->warehouse?->name, 'direction' => $m->direction, 'type_label' => $m->typeLabel(),
                'qty' => $m->qty, 'total_cost' => $canCost ? $m->total_cost : null, 'reference_number' => $m->reference_number, 'reference_url' => $this->referenceUrl($m),
                'reason' => $m->reason, 'user' => $m->creator?->name, 'is_reversed' => $m->is_reversed,
            ]),
            'summary' => ['count' => (int) $sum->cnt, 'value_in' => $canCost ? ($sum->value_in ?? 0) : null, 'value_out' => $canCost ? ($sum->value_out ?? 0) : null],
            'filters' => $f,
            'options' => $this->options() + ['types' => collect(StockMovement::TYPES)->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values()],
        ]);
    }

    /** Riwayat perubahan HPP produk (sebelum/sesudah) — urut entri transaksi. */
    public function costHistory(Request $request): Response
    {
        Gate::authorize('product.view_cost');
        $f = array_merge(['product_id' => '', 'from' => now()->subDays(29)->toDateString(), 'to' => now()->toDateString(), 'changed_only' => '1'],
            $request->only(['product_id', 'from', 'to', 'changed_only']));

        $rows = ProductCostHistory::with(['product:id,sku,name', 'movement:id,date,type,direction,qty,unit_cost,reference_number,reference_type,reference_id'])
            ->whereBetween('created_at', [Carbon::parse($f['from'])->startOfDay(), Carbon::parse($f['to'])->endOfDay()])
            ->when($f['product_id'], fn ($q, $v) => $q->where('product_id', $v))
            ->when($f['changed_only'] === '1', fn ($q) => $q->whereColumn('cost_before', '!=', 'cost_after'))
            ->latest('id')->paginate(40)->withQueryString()
            ->through(fn (ProductCostHistory $h) => [
                'id' => $h->id, 'created_at' => $h->created_at, 'product_id' => $h->product_id, 'product' => $h->product?->name, 'sku' => $h->product?->sku, 'method' => $h->method,
                'type_label' => $h->movement?->typeLabel(), 'direction' => $h->movement?->direction, 'qty' => $h->movement?->qty, 'unit_cost' => $h->movement?->unit_cost,
                'reference_number' => $h->movement?->reference_number, 'reference_url' => $h->movement ? $this->referenceUrl($h->movement) : null,
                'qty_before' => $h->qty_before, 'cost_before' => $h->cost_before, 'qty_after' => $h->qty_after, 'cost_after' => $h->cost_after, 'value_after' => $h->value_after,
            ]);

        $selected = $f['product_id'] ? Product::find($f['product_id'], ['id', 'sku', 'name']) : null;

        return Inertia::render('inventory/cost-history', ['rows' => $rows, 'filters' => $f, 'selected_product' => $selected]);
    }

    /** Analisa stok & rekomendasi order (berdasarkan rata-rata penjualan harian). */
    public function analysis(Request $request): Response
    {
        Gate::authorize('inventory.view');
        $f = array_merge(['days' => '30', 'cover_days' => '14', 'warehouse_id' => '', 'category_id' => '', 'only_need' => '1', 'q' => ''],
            $request->only(['days', 'cover_days', 'warehouse_id', 'category_id', 'only_need', 'q']));
        $days = max(1, min(365, (int) $f['days']));
        $cover = max(1, min(180, (int) $f['cover_days']));
        $since = now()->subDays($days)->startOfDay();

        // penjualan bersih = keluar karena penjualan dikurangi pembatalannya
        $sold = StockMovement::where('type', 'sale')->where('is_reversed', false)->where('date', '>=', $since)
            ->when($f['warehouse_id'], fn ($q, $v) => $q->where('warehouse_id', $v))
            ->groupBy('product_id')->selectRaw('product_id, SUM(qty) as qty')->pluck('qty', 'product_id');

        $stockMap = $f['warehouse_id']
            ? DB::table('warehouse_stocks')->where('warehouse_id', $f['warehouse_id'])->pluck('qty', 'product_id')
            : null;
        $leadTimes = DB::table('product_suppliers')->where('is_primary', true)->pluck('lead_time_days', 'product_id');

        $rows = $this->stockable()->with(['baseUnit:id,code', 'category:id,name'])
            ->when($f['category_id'], fn ($q, $v) => $q->where('category_id', $v))
            ->when($f['q'], fn ($q, $s) => $q->where(fn ($w) => $w->where('name', 'like', "%{$s}%")->orWhere('sku', 'like', "%{$s}%")))
            ->orderBy('name')->get()
            ->map(function (Product $p) use ($sold, $stockMap, $days, $cover, $leadTimes) {
                $qtySold = (string) ($sold[$p->id] ?? '0');
                $avg = Dec::div($qtySold, $days, 2);
                $stock = $stockMap ? (string) ($stockMap[$p->id] ?? '0') : (string) $p->stock_qty;
                $lead = (int) ($leadTimes[$p->id] ?? 0);
                $needed = Dec::mul($avg, $cover + $lead, 2);
                $target = Dec::cmp($needed, $p->min_stock) > 0 ? $needed : (string) $p->min_stock;
                $recommend = Dec::sub($target, $stock, 0);
                $daysLeft = Dec::isPositive($avg) ? (int) floor((float) Dec::div($stock, $avg, 2)) : null;

                return [
                    'id' => $p->id, 'sku' => $p->sku, 'name' => $p->name, 'unit' => $p->baseUnit?->code, 'category' => $p->category?->name,
                    'sold' => $qtySold, 'avg_per_day' => $avg, 'stock' => $stock, 'min_stock' => $p->min_stock, 'lead_time' => $lead,
                    'needed' => $target, 'recommend' => Dec::isPositive($recommend) ? (string) ceil((float) $recommend) : '0', 'days_left' => $daysLeft,
                ];
            })
            ->when($f['only_need'] === '1', fn ($c) => $c->filter(fn ($r) => (float) $r['recommend'] > 0))
            ->sortBy([['days_left', 'asc'], ['recommend', 'desc']])->values();

        return Inertia::render('inventory/analysis', [
            'rows' => $rows->take(500),
            'total' => $rows->count(),
            'filters' => $f,
            'options' => $this->options(),
        ]);
    }

    private function stockable(): Builder
    {
        return Product::query()->where('products.track_stock', true)->where('products.has_variants', false)
            ->whereIn('products.type', ['goods', 'raw_material'])->where('products.is_active', true);
    }

    private function referenceUrl(StockMovement $m): ?string
    {
        return match ($m->reference_type) {
            (new StockDocument)->getMorphClass() => ($doc = StockDocument::find($m->reference_id, ['id', 'direction'])) ? route('inventory.documents.show', [$doc->direction, $doc->id]) : null,
            (new StockTransfer)->getMorphClass() => route('inventory.transfers.show', $m->reference_id),
            (new StockOpname)->getMorphClass() => route('inventory.opnames.show', $m->reference_id),
            default => null,
        };
    }

    private function options(): array
    {
        return [
            'warehouses' => Warehouse::where('is_active', true)->where('is_transit', false)->orderBy('name')->get(['id', 'name'])->map(fn ($w) => ['value' => (string) $w->id, 'label' => $w->name]),
            'categories' => ProductCategory::orderBy('name')->get(['id', 'name'])->map(fn ($c) => ['value' => (string) $c->id, 'label' => $c->name]),
        ];
    }
}
