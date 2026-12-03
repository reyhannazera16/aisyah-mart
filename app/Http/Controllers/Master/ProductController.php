<?php

namespace App\Http\Controllers\Master;

use App\Domain\Catalog\ProductService;
use App\Domain\Sales\ScaleBarcode;
use App\Domain\Support\CurrentBusiness;
use App\Domain\Support\Dec;
use App\Http\Controllers\Controller;
use App\Http\Requests\Master\ProductRequest;
use App\Models\Brand;
use App\Models\PriceLevel;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductSerial;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\Unit;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Picqer\Barcode\Renderers\SvgRenderer;
use Picqer\Barcode\Types\TypeCode128;

class ProductController extends Controller
{
    public function __construct(private ProductService $service) {}

    public function index(Request $request): Response
    {
        Gate::authorize('product.view');
        $canCost = $request->user()->can('product.view_cost');

        $f = $request->only(['q', 'category_id', 'brand_id', 'type', 'status']);
        $q = trim((string) ($f['q'] ?? ''));
        $status = $f['status'] ?? 'active';

        $products = $this->filtered($f)
            ->with(['category:id,name', 'brand:id,name', 'baseUnit:id,code', 'units:id,product_id,barcode'])
            ->withCount('variants')
            ->orderBy('name')
            ->paginate(25)->withQueryString()
            ->through(fn (Product $p) => [
                'id' => $p->id,
                'sku' => $p->sku,
                'name' => $p->name,
                'type' => $p->type,
                'image_url' => $p->image_path ? Storage::url($p->image_path) : null,
                'category' => $p->category?->name,
                'brand' => $p->brand?->name,
                'unit' => $p->baseUnit?->code,
                'barcode' => $p->units->firstWhere('barcode', '!=', null)?->barcode,
                'selling_price' => $p->selling_price,
                'current_cost' => $canCost && ! $p->isCostEstimated() ? $p->current_cost : null,
                'margin_percent' => $canCost ? $p->marginPercent() : null,
                'min_stock' => $p->min_stock,
                'stock' => $this->stockOf($p),
                'variants_count' => $p->variants_count,
                'is_active' => $p->is_active,
            ]);

        return Inertia::render('products/index', [
            'products' => $products,
            'filters' => ['q' => $q, 'category_id' => $f['category_id'] ?? '', 'brand_id' => $f['brand_id'] ?? '', 'type' => $f['type'] ?? '', 'status' => $status],
            'options' => $this->options(minimal: true),
            'can' => [
                'create' => $request->user()->can('product.create'),
                'update' => $request->user()->can('product.update'),
                'delete' => $request->user()->can('product.delete'),
                'view_cost' => $canCost,
                'update_price' => $request->user()->can('product.update_price'),
            ],
            'total' => $products->total(),
        ]);
    }

    public function create(Request $request): Response
    {
        Gate::authorize('product.create');

        return Inertia::render('products/form', ['product' => null, 'options' => $this->options(), 'can' => $this->formCan($request)]);
    }

    public function store(ProductRequest $request): RedirectResponse
    {
        $product = $this->service->save($request->validated(), null, $request->file('image'));

        return redirect()->route('products.show', $product)->with('success', "Produk {$product->name} berhasil disimpan.");
    }

    public function show(Request $request, Product $product): Response
    {
        Gate::authorize('product.view');
        $canCost = $request->user()->can('product.view_cost');
        $product->load(['category:id,name', 'brand:id,name', 'baseUnit:id,code,name', 'units.unit:id,code,name', 'prices.priceLevel:id,name', 'prices.productUnit.unit:id,code',
            'suppliers.supplier:id,code,name', 'bundleItems.component:id,sku,name', 'variants.units', 'priceHistories.changedBy:id,name', 'parent:id,name']);

        return Inertia::render('products/show', [
            'product' => array_merge($product->toArray(), [
                'image_url' => $product->image_path ? Storage::url($product->image_path) : null,
                'current_cost' => $canCost ? $product->current_cost : null,
                'last_purchase_price' => $canCost ? $product->last_purchase_price : null,
                'margin_amount' => $canCost ? $product->marginAmount() : null,
                'margin_percent' => $canCost ? $product->marginPercent() : null,
                'cost_estimated' => $product->isCostEstimated(),
                'stock' => $this->stockOf($product),
                'stock_value' => $canCost ? $product->stock_value : null,
                'price_histories' => $product->priceHistories->filter(fn ($h) => $canCost || $h->type === 'selling')->take(30)->values(),
                'warehouse_stocks' => DB::table('warehouse_stocks')->join('warehouses', 'warehouses.id', '=', 'warehouse_stocks.warehouse_id')
                    ->where('product_id', $product->id)->where(fn ($q) => $q->where('warehouses.is_transit', false)->orWhere('qty', '!=', 0))
                    ->orderBy('warehouses.name')->get(['warehouses.id', 'warehouses.name', 'warehouses.is_transit', 'qty']),
                'recent_movements' => StockMovement::where('product_id', $product->id)->with('warehouse:id,name,is_transit')->latest('id')->limit(8)->get()
                    ->map(fn ($m) => ['id' => $m->id, 'date' => $m->date, 'type_label' => $m->typeLabel(), 'direction' => $m->direction, 'qty' => $m->qty,
                        'warehouse' => $m->warehouse?->is_transit ? 'Dalam perjalanan' : $m->warehouse?->name, 'reference_number' => $m->reference_number, 'after' => $m->warehouse_qty_after]),
            ]),
            'can' => [
                'update' => $request->user()->can('product.update'),
                'delete' => $request->user()->can('product.delete'),
                'view_cost' => $canCost,
            ],
        ]);
    }

    public function edit(Request $request, Product $product): Response
    {
        Gate::authorize('product.update');
        $product->load(['units', 'prices.productUnit', 'suppliers', 'bundleItems.component:id,sku,name', 'variants.units']);

        $data = $product->toArray();
        $data['image_url'] = $product->image_path ? Storage::url($product->image_path) : null;
        $data['container_label'] = $product->container ? "{$product->container->name} ({$product->container->sku})" : null;
        $data['prices'] = $product->prices->map(fn ($p) => ['unit_id' => $p->productUnit->unit_id, 'price_level_id' => $p->price_level_id, 'min_qty' => $p->min_qty, 'price' => $p->price, 'discount' => $p->discount]);
        $data['variants'] = $product->variants->where('is_active', true)->values()->map(fn ($v) => [
            'id' => $v->id, 'variant_name' => $v->variant_name, 'sku' => $v->sku, 'barcode' => $v->units->first()?->barcode,
            'selling_price' => $v->selling_price, 'purchase_price' => $v->last_purchase_price,
        ]);

        return Inertia::render('products/form', ['product' => $data, 'options' => $this->options(), 'can' => $this->formCan($request)]);
    }

    public function update(ProductRequest $request, Product $product): RedirectResponse
    {
        $this->service->save($request->validated(), $product, $request->file('image'), $request->user()->can('product.update_price'));

        return redirect()->route('products.show', $product)->with('success', 'Perubahan produk berhasil disimpan.');
    }

    public function destroy(Product $product): RedirectResponse
    {
        Gate::authorize('product.delete');

        $hasHistory = collect([['stock_movements', 'product_id'], ['sale_items', 'product_id'], ['purchase_order_items', 'product_id']])
            ->contains(fn ($t) => Schema::hasTable($t[0]) && DB::table($t[0])->where($t[1], $product->id)->exists());

        if ($hasHistory) {
            $product->update(['is_active' => false]);

            return redirect()->route('products.index')->with('success', 'Produk sudah memiliki histori transaksi, sehingga dinonaktifkan (tidak dihapus).');
        }

        DB::transaction(function () use ($product) {
            $product->variants()->delete();
            $product->delete();
        });

        return redirect()->route('products.index')->with('success', 'Produk berhasil dihapus.');
    }

    /** Barcode Code128 (SVG) untuk label & cetak. */
    public function barcode(Request $request, Product $product)
    {
        Gate::authorize('product.view');
        $code = $request->query('code') ?: ($product->units()->whereNotNull('barcode')->value('barcode') ?? $product->sku);
        abort_unless($code === $product->sku || $product->units()->where('barcode', $code)->exists(), 404);

        $barcode = (new TypeCode128)->getBarcode($code);
        $svg = (new SvgRenderer)->render($barcode, $barcode->getWidth() * 2, 60);

        return response($svg, 200, ['Content-Type' => 'image/svg+xml', 'Cache-Control' => 'private, max-age=3600']);
    }

    public function qrcode(Product $product)
    {
        Gate::authorize('product.view');
        $writer = new Writer(new ImageRenderer(new RendererStyle(180, 1), new SvgImageBackEnd));

        return response($writer->writeString('PRD:'.$product->sku), 200, ['Content-Type' => 'image/svg+xml', 'Cache-Control' => 'private, max-age=3600']);
    }

    /** Pencarian cepat untuk scanner/POS/picker: SKU, barcode satuan, atau nama. */
    public function lookup(Request $request): JsonResponse
    {
        Gate::authorize('product.view');
        $q = trim((string) $request->query('q', ''));
        if ($q === '') {
            return response()->json([]);
        }
        $code = str_starts_with($q, 'PRD:') ? substr($q, 4) : $q;
        // barcode timbangan: [prefix][PLU][berat/harga] → produk dengan SKU/barcode = PLU
        $scale = ScaleBarcode::parse($code);
        if ($scale) {
            $plus = ScaleBarcode::pluCandidates($scale['plu']);
            $scaleProduct = Product::where('is_active', true)->where(fn ($w) => $w->whereIn('sku', $plus)->orWhereHas('units', fn ($u) => $u->whereIn('barcode', $plus)))->first();
        }
        // scan nomor seri (IMEI/SN) langsung menemukan produknya
        $serial = ProductSerial::where('serial', mb_strtoupper($code))->where('status', 'in_stock')
            ->when($request->integer('warehouse_id'), fn ($w, $id) => $w->where('warehouse_id', $id))->first();
        $canCost = $request->user()->can('product.view_cost');
        $warehouseId = $request->integer('warehouse_id') ?: null;

        $results = Product::query()
            ->where('is_active', true)
            ->where('has_variants', false)
            ->with(['baseUnit:id,code', 'container:id,name', 'units' => fn ($u) => $u->with('unit:id,code')])
            ->where(fn ($w) => $w->where('sku', $code)->orWhereHas('units', fn ($u) => $u->where('barcode', $code))->when($serial, fn ($s) => $s->orWhere('id', $serial->product_id))->when($scaleProduct ?? null, fn ($s, $sp) => $s->orWhere('id', $sp->id))
                ->orWhere('name', 'like', "%{$q}%")->orWhere('sku', 'like', "{$q}%"))
            ->when($request->query('type'), fn ($w, $t) => $w->whereIn('type', explode(',', $t)))
            ->when($request->boolean('stock'), fn ($w) => $w->where('track_stock', true)->whereIn('type', ['goods', 'raw_material']))
            ->limit(20)->get();
        $available = $warehouseId ? DB::table('warehouse_stocks')->where('warehouse_id', $warehouseId)->whereIn('product_id', $results->pluck('id'))->pluck('qty', 'product_id') : collect();

        $results = $results
            ->map(fn (Product $p) => [
                'id' => $p->id, 'sku' => $p->sku, 'name' => $p->name, 'unit' => $p->baseUnit?->code, 'selling_price' => $p->selling_price,
                'exact' => $p->sku === $code || $p->units->contains('barcode', $code) || $serial?->product_id === $p->id || ($scaleProduct ?? null)?->id === $p->id,
                // qty dari timbangan (satuan dasar, mis. KG); mode harga → qty = harga ÷ harga jual
                'scale_qty' => ($scaleProduct ?? null)?->id === $p->id
                    ? ($scale['mode'] === 'weight' ? $scale['value'] : (Dec::isPositive((string) $p->selling_price) ? Dec::div($scale['value'], $p->selling_price, 3) : null)) : null,
                'use_serial' => (bool) $p->use_serial,
                'matched_serial' => $serial?->product_id === $p->id ? $serial->serial : null,
                'matched_unit' => $p->units->firstWhere('barcode', $code)?->only(['unit_id', 'conversion', 'selling_price']),
                'units' => $p->units->map(fn ($u) => ['unit_id' => $u->unit_id, 'code' => $u->unit?->code, 'conversion' => $u->conversion, 'barcode' => $u->barcode, 'is_default_purchase' => $u->is_default_purchase]),
                'base_unit_id' => $p->base_unit_id,
                'available' => $warehouseId ? ($available[$p->id] ?? '0') : (string) $p->stock_qty,
                'current_cost' => $canCost ? $p->current_cost : null,
                'last_purchase_price' => $canCost ? $p->last_purchase_price : null,
                'container' => $p->container?->name,
            ])
            ->sortByDesc('exact')->values();

        return response()->json($results);
    }

    /** Aksi massal: ubah kategori/merek/status/tampil di POS/harga jual untuk produk terpilih atau semua hasil filter. */
    public function bulk(Request $request): RedirectResponse
    {
        Gate::authorize('product.update');
        $bid = CurrentBusiness::id();
        $data = $request->validate([
            'action' => ['required', Rule::in(['category', 'brand', 'activate', 'deactivate', 'pos_show', 'pos_hide', 'price'])],
            'scope' => ['required', 'in:ids,filter'],
            'ids' => ['required_if:scope,ids', 'array', 'max:1000'], 'ids.*' => ['integer'],
            'filters' => ['array'],
            'category_id' => ['nullable', Rule::requiredIf($request->input('action') === 'category'), Rule::exists('product_categories', 'id')->where('business_id', $bid)],
            'brand_id' => ['nullable', Rule::exists('brands', 'id')->where('business_id', $bid)],
            'price_mode' => [Rule::requiredIf($request->input('action') === 'price'), 'nullable', 'in:set,percent,amount'],
            'price_value' => [Rule::requiredIf($request->input('action') === 'price'), 'nullable', 'numeric', 'between:-999999999,999999999'],
            'rounding' => ['nullable', 'integer', 'in:0,100,500,1000'],
        ], ['category_id.required' => 'Pilih kategori tujuan.', 'price_value.required' => 'Isi nilai perubahan harga.']);
        if ($data['action'] === 'price') {
            Gate::authorize('product.update_price');
        }
        $query = $data['scope'] === 'filter' ? $this->filtered($data['filters'] ?? []) : Product::whereIn('id', $data['ids'] ?? []);
        $count = $this->service->bulk($query, $data);

        return back()->with('success', "{$count} produk diperbarui.");
    }

    private function filtered(array $f)
    {
        $q = trim((string) ($f['q'] ?? ''));
        $status = $f['status'] ?? 'active';

        return Product::query()
            ->whereNull('parent_id')
            ->when($q !== '', fn ($w) => $w->where(fn ($s) => $s->where('name', 'like', "%{$q}%")->orWhere('sku', 'like', "%{$q}%")
                ->orWhereHas('units', fn ($u) => $u->where('barcode', $q))
                ->orWhereHas('variants', fn ($v) => $v->where('sku', 'like', "%{$q}%")->orWhereHas('units', fn ($u) => $u->where('barcode', $q)))))
            ->when($f['category_id'] ?? null, fn ($w, $v) => $w->where('category_id', $v))
            ->when($f['brand_id'] ?? null, fn ($w, $v) => $w->where('brand_id', $v))
            ->when($f['type'] ?? null, fn ($w, $v) => $w->where('type', $v))
            ->when($status !== 'all', fn ($w) => $w->where('is_active', $status === 'active'));
    }

    private function stockOf(Product $product): ?string
    {
        // Stok total dari inventory ledger; null untuk produk yang tidak dilacak (jasa/paket/induk varian)
        return $product->track_stock && ! $product->has_variants && ! in_array($product->type, ['service', 'bundle'], true)
            ? (string) $product->stock_qty : null;
    }

    private function formCan(Request $request): array
    {
        return ['update_price' => $request->user()->can('product.update_price') || ! $request->route('product'), 'view_cost' => $request->user()->can('product.view_cost'),
            'serial' => (bool) CurrentBusiness::get()->setting('use_serial_number', false)];
    }

    private function options(bool $minimal = false): array
    {
        $opt = fn ($rows, $label = 'name') => $rows->map(fn ($r) => ['value' => (string) $r->id, 'label' => is_callable($label) ? $label($r) : $r->{$label}])->values();

        $base = [
            'categories' => $opt(ProductCategory::orderBy('name')->get(['id', 'name'])),
            'brands' => $opt(Brand::orderBy('name')->get(['id', 'name'])),
            'types' => collect(Product::TYPES)->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
        ];
        if ($minimal) {
            return $base;
        }

        return $base + [
            'units' => $opt(Unit::orderBy('code')->get(['id', 'code', 'name']), fn ($u) => "{$u->code} — {$u->name}"),
            'price_levels' => $opt(PriceLevel::orderByDesc('is_default')->orderBy('name')->get(['id', 'name'])),
            'suppliers' => $opt(Supplier::where('is_active', true)->orderBy('name')->get(['id', 'code', 'name']), fn ($s) => "{$s->name} ({$s->code})"),
            'default_tax_rate' => (float) (auth()->user()->business?->setting('default_tax_rate') ?? 11),
        ];
    }
}
