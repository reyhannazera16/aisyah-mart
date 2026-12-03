<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductSerial;
use App\Models\Sale;
use App\Models\SalesReturn;
use App\Models\SerialMovement;
use App\Models\StockMovement;
use App\Models\Warehouse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** Pelacakan nomor seri: cari unit, lihat riwayatnya, dan daftar unit tersedia per gudang. */
class SerialController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('inventory.view');
        $f = array_merge(['q' => '', 'product_id' => '', 'warehouse_id' => '', 'status' => ''], array_filter($request->only(['q', 'product_id', 'warehouse_id', 'status'])));

        return Inertia::render('inventory/serials', [
            'rows' => ProductSerial::with(['product:id,sku,name', 'warehouse:id,name'])
                ->when($f['q'], fn ($w, $q) => $w->where('serial', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], mb_strtoupper(trim($q))).'%'))
                ->when($f['product_id'], fn ($w, $v) => $w->where('product_id', $v))
                ->when($f['warehouse_id'], fn ($w, $v) => $w->where('warehouse_id', $v))
                ->when($f['status'], fn ($w, $v) => $w->where('status', $v))
                ->latest('updated_at')->paginate(30)->withQueryString()
                ->through(fn (ProductSerial $s) => ['id' => $s->id, 'serial' => $s->serial, 'product' => $s->product?->only(['id', 'sku', 'name']),
                    'warehouse' => $s->warehouse?->name, 'status' => $s->status, 'status_label' => ProductSerial::STATUSES[$s->status] ?? $s->status,
                    'is_generated' => $s->is_generated, 'first_in_at' => $s->first_in_at, 'last_reference_number' => $s->last_reference_number,
                    'last_type' => $s->last_type ? (StockMovement::TYPES[$s->last_type] ?? $s->last_type) : null, 'updated_at' => $s->updated_at]),
            'filters' => $f,
            'summary' => ['in_stock' => ProductSerial::where('status', 'in_stock')->count(), 'out' => ProductSerial::where('status', 'out')->count(),
                'products' => Product::where('use_serial', true)->count()],
            'options' => [
                'products' => Product::where('use_serial', true)->orderBy('name')->get(['id', 'sku', 'name'])->map(fn ($p) => ['value' => (string) $p->id, 'label' => "{$p->name} ({$p->sku})"]),
                'warehouses' => Warehouse::orderBy('name')->get(['id', 'name'])->map(fn ($w) => ['value' => (string) $w->id, 'label' => $w->name]),
            ],
        ]);
    }

    public function show(ProductSerial $serial): JsonResponse
    {
        Gate::authorize('inventory.view');
        $serial->load('product:id,sku,name');

        return response()->json([
            'serial' => $serial->serial, 'product' => $serial->product?->only(['id', 'sku', 'name']),
            'history' => SerialMovement::with(['warehouse:id,name', 'reference'])->where('product_serial_id', $serial->id)->orderBy('date')->orderBy('id')->get()
                ->map(fn (SerialMovement $m) => ['date' => $m->date, 'direction' => $m->direction, 'type' => StockMovement::TYPES[$m->type] ?? $m->type,
                    'warehouse' => $m->warehouse?->name, 'number' => $m->reference_number, 'url' => $this->urlOf($m),
                    'party' => $m->reference instanceof Sale ? $m->reference->customer?->name : null]),
        ]);
    }

    /** Nomor seri yang ada di gudang (untuk dipilih saat barang keluar). */
    public function available(Request $request): JsonResponse
    {
        Gate::authorize('product.view');

        return response()->json(ProductSerial::where('product_id', $request->integer('product_id'))->where('warehouse_id', $request->integer('warehouse_id'))
            ->where('status', 'in_stock')->orderBy('first_in_at')->orderBy('id')->limit(500)->pluck('serial'));
    }

    private function urlOf(SerialMovement $m): ?string
    {
        $r = $m->reference;

        return match (true) {
            $r instanceof Sale => "/sales/{$r->id}",
            $r instanceof SalesReturn => "/sales/{$r->sale_id}",
            default => null,
        };
    }
}
