<?php

namespace App\Http\Controllers\Inventory;

use App\Domain\Inventory\StockDocumentService;
use App\Domain\Proofs\ProofService;
use App\Domain\Support\CurrentBusiness;
use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\Customer;
use App\Models\StockDocument;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\TransactionProof;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Barang masuk (/inventory/in) dan barang keluar (/inventory/out).
 */
class StockDocumentController extends Controller
{
    public function __construct(private StockDocumentService $service) {}

    private function dir(Request $request): string
    {
        return $request->route('direction');
    }

    private function perm(string $dir): string
    {
        return $dir === 'in' ? 'inventory.stock_in' : 'inventory.stock_out';
    }

    public function index(Request $request): Response
    {
        $dir = $this->dir($request);
        Gate::authorize('inventory.view');
        $f = array_merge(['q' => '', 'status' => '', 'source' => '', 'warehouse_id' => '', 'from' => '', 'to' => ''], $request->only(['q', 'status', 'source', 'warehouse_id', 'from', 'to']));

        $docs = StockDocument::where('direction', $dir)
            ->with(['warehouse:id,name', 'supplier:id,name', 'customer:id,name', 'creator:id,name'])->withCount('items')
            ->when($f['q'], fn ($w, $q) => $w->where(fn ($s) => $s->where('number', 'like', "%{$q}%")->orWhere('reference', 'like', "%{$q}%")
                ->orWhereHas('items.product', fn ($p) => $p->where('name', 'like', "%{$q}%")->orWhere('sku', $q))))
            ->when($f['status'], fn ($w, $v) => $w->where('status', $v))
            ->when($f['source'], fn ($w, $v) => $w->where('source', $v))
            ->when($f['warehouse_id'], fn ($w, $v) => $w->where('warehouse_id', $v))
            ->when($f['from'], fn ($w, $v) => $w->where('date', '>=', $v.' 00:00:00'))
            ->when($f['to'], fn ($w, $v) => $w->where('date', '<=', $v.' 23:59:59'))
            ->latest('date')->latest('id')
            ->paginate(20)->withQueryString()
            ->through(fn (StockDocument $d) => [
                'id' => $d->id, 'number' => $d->number, 'date' => $d->date, 'source' => $d->source, 'source_label' => $d->sourceLabel(),
                'warehouse' => $d->warehouse?->name, 'partner' => $d->supplier?->name ?? $d->customer?->name, 'reference' => $d->reference,
                'items_count' => $d->items_count, 'total' => $d->total, 'status' => $d->status, 'creator' => $d->creator?->name,
            ]);

        return Inertia::render('inventory/documents/index', [
            'direction' => $dir,
            'documents' => $docs,
            'filters' => $f,
            'options' => $this->options($dir),
            'can' => ['create' => $request->user()->can($this->perm($dir)), 'view_cost' => $request->user()->can('product.view_cost')],
        ]);
    }

    public function create(Request $request): Response
    {
        $dir = $this->dir($request);
        Gate::authorize($this->perm($dir));

        return Inertia::render('inventory/documents/form', [
            'direction' => $dir,
            'document' => null,
            'options' => $this->options($dir),
            'defaults' => ['source' => $request->query('source', $dir === 'in' ? 'purchase' : 'internal_use'), 'warehouse_id' => (string) (Warehouse::where('is_default', true)->value('id') ?? '')],
            'can' => ['view_cost' => $request->user()->can('product.view_cost')],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $dir = $this->dir($request);
        Gate::authorize($this->perm($dir));
        $data = $this->validated($request, $dir);
        $proofIds = $this->proofIds($request);
        if ($request->boolean('post') && ! $request->hasFile('attachments')) {
            app(ProofService::class)->requireProofs('stock_document', $proofIds);
        }
        $doc = $this->service->save($data + ['direction' => $dir]);
        $this->storeAttachments($request, $doc);
        app(ProofService::class)->attach($doc, $proofIds, 'stock_document');
        if ($request->boolean('post')) {
            $this->service->post($doc);

            return redirect()->route('inventory.documents.show', [$dir, $doc])->with('success', "{$doc->number} diposting. Stok sudah diperbarui.");
        }

        return redirect()->route('inventory.documents.show', [$dir, $doc])->with('success', "{$doc->number} disimpan sebagai draft. Stok belum berubah sampai diposting.");
    }

    public function show(Request $request, string $direction, StockDocument $document): Response
    {
        abort_unless($document->direction === $direction, 404);
        Gate::authorize('inventory.view');
        $canCost = $request->user()->can('product.view_cost');
        $document->load(['items.product:id,sku,name', 'items.unit:id,code', 'warehouse:id,name', 'supplier:id,code,name', 'customer:id,code,name',
            'creator:id,name', 'poster:id,name', 'voider:id,name', 'attachments']);

        $movements = StockMovement::where('reference_type', $document->getMorphClass())->where('reference_id', $document->id)
            ->with('product:id,name')->orderBy('id')->get()
            ->map(fn ($m) => ['id' => $m->id, 'date' => $m->date, 'product' => $m->product?->name, 'product_id' => $m->product_id, 'direction' => $m->direction, 'type' => $m->typeLabel(),
                'qty' => $m->qty, 'unit_cost' => $canCost ? $m->unit_cost : null, 'total_cost' => $canCost ? $m->total_cost : null,
                'before' => $m->warehouse_qty_before, 'after' => $m->warehouse_qty_after, 'reason' => $m->reason]);

        return Inertia::render('inventory/documents/show', [
            'direction' => $direction,
            'document' => array_merge($document->toArray(), [
                'source_label' => $document->sourceLabel(),
                'total' => $canCost ? $document->total : null,
                'items' => $document->items->map(fn ($i) => array_merge($i->toArray(), $canCost ? [] : ['unit_price' => null, 'unit_cost' => null, 'total_cost' => null, 'extra_cost' => null, 'discount' => null])),
                'attachments' => $document->attachments->map(fn (Attachment $a) => ['id' => $a->id, 'name' => $a->original_name, 'size' => $a->size, 'url' => route('attachments.show', $a)]),
            ]),
            'movements' => $movements,
            'can' => [
                'edit' => $document->status === 'draft' && $request->user()->can($this->perm($direction)),
                'post' => $document->status === 'draft' && $request->user()->can($this->perm($direction)),
                'void' => $document->status === 'posted' && $request->user()->can('inventory.void'),
                'view_cost' => $canCost,
            ],
        ]);
    }

    public function edit(Request $request, string $direction, StockDocument $document): Response|RedirectResponse
    {
        abort_unless($document->direction === $direction, 404);
        Gate::authorize($this->perm($direction));
        if ($document->status !== 'draft') {
            return redirect()->route('inventory.documents.show', [$direction, $document])->with('error', 'Dokumen yang sudah diposting tidak dapat diubah.');
        }
        $document->load(['items.product:id,sku,name,base_unit_id,current_cost,use_serial', 'items.product.units.unit:id,code', 'items.product.baseUnit:id,code']);
        $available = WarehouseStock::where('warehouse_id', $document->warehouse_id)->whereIn('product_id', $document->items->pluck('product_id'))->pluck('qty', 'product_id');
        $canCost = $request->user()->can('product.view_cost');

        return Inertia::render('inventory/documents/form', [
            'direction' => $direction,
            'document' => array_merge($document->toArray(), [
                'items' => $document->items->map(fn ($i) => [
                    'product_id' => $i->product_id, 'unit_id' => $i->unit_id, 'qty' => $i->qty, 'unit_price' => $i->unit_price, 'discount' => $i->discount, 'notes' => $i->notes,
                    'product' => ['sku' => $i->product->sku, 'name' => $i->product->name, 'use_serial' => (bool) $i->product->use_serial],
                    'base_unit_id' => $i->product->base_unit_id, 'serials' => $i->serials ?? [],
                    'units' => $i->product->units->map(fn ($u) => ['unit_id' => (string) $u->unit_id, 'code' => $u->unit?->code ?? '', 'conversion' => (string) $u->conversion])
                        ->whenEmpty(fn ($c) => $c->push(['unit_id' => (string) $i->product->base_unit_id, 'code' => $i->product->baseUnit?->code ?? '', 'conversion' => '1'])),
                    'available' => (string) ($available[$i->product_id] ?? 0),
                    'cost' => $canCost ? (string) $i->product->current_cost : '',
                ]),
            ]),
            'options' => $this->options($direction),
            'defaults' => [],
            'can' => ['view_cost' => $request->user()->can('product.view_cost')],
        ]);
    }

    public function update(Request $request, string $direction, StockDocument $document): RedirectResponse
    {
        abort_unless($document->direction === $direction, 404);
        Gate::authorize($this->perm($direction));
        $proofIds = $this->proofIds($request);
        $doc = $this->service->save($this->validated($request, $direction), $document);
        $this->storeAttachments($request, $doc);
        app(ProofService::class)->attach($doc, $proofIds, 'stock_document');
        if ($request->boolean('post')) {
            $this->ensureProof($doc);
            $this->service->post($doc);

            return redirect()->route('inventory.documents.show', [$direction, $doc])->with('success', "{$doc->number} diposting. Stok sudah diperbarui.");
        }

        return redirect()->route('inventory.documents.show', [$direction, $doc])->with('success', 'Draft disimpan.');
    }

    public function post(string $direction, StockDocument $document): RedirectResponse
    {
        abort_unless($document->direction === $direction, 404);
        Gate::authorize($this->perm($direction));
        $this->ensureProof($document);
        $this->service->post($document);

        return back()->with('success', "{$document->number} diposting. Stok sudah diperbarui.");
    }

    private function proofIds(Request $request): array
    {
        return $request->validate(['proof_ids' => ['nullable', 'array', 'max:10'], 'proof_ids.*' => ['integer']])['proof_ids'] ?? [];
    }

    /** Dokumen wajib punya bukti (gambar terverifikasi atau lampiran) sebelum diposting. */
    private function ensureProof(StockDocument $doc): void
    {
        $has = $doc->attachments()->exists() || TransactionProof::where('proofable_type', $doc->getMorphClass())->where('proofable_id', $doc->id)->exists();
        if (! $has && ProofService::required('stock_document')) {
            throw ValidationException::withMessages(['proof_ids' => 'Lampirkan bukti (foto nota/surat jalan/barang) sebelum memposting.']);
        }
    }

    public function void(Request $request, string $direction, StockDocument $document): RedirectResponse
    {
        abort_unless($document->direction === $direction, 404);
        Gate::authorize('inventory.void');
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']], ['reason.required' => 'Alasan pembatalan wajib diisi.', 'reason.min' => 'Alasan minimal 5 karakter.']);
        $this->service->void($document, $data['reason']);

        return back()->with('success', "{$document->number} dibatalkan. Stok dikembalikan dengan transaksi pembalik; histori tetap tersimpan.");
    }

    public function destroy(string $direction, StockDocument $document): RedirectResponse
    {
        abort_unless($document->direction === $direction, 404);
        Gate::authorize($this->perm($direction));
        if ($document->status !== 'draft') {
            return back()->with('error', 'Dokumen yang sudah diposting tidak boleh dihapus. Gunakan Batalkan.');
        }
        $document->delete();

        return redirect()->route('inventory.documents.index', $direction)->with('success', 'Draft dihapus.');
    }

    private function validated(Request $request, string $dir): array
    {
        $bid = CurrentBusiness::id();
        $sources = array_keys($dir === 'in' ? StockDocument::IN_SOURCES : StockDocument::OUT_SOURCES);
        if (is_string($request->input('items'))) {
            $request->merge(['items' => json_decode($request->input('items'), true) ?? []]);
        }

        return $request->validate([
            'source' => ['required', Rule::in($sources)],
            'date' => ['required', 'date', 'before_or_equal:'.now()->addDay()->toDateString()],
            'warehouse_id' => ['required', Rule::exists('warehouses', 'id')->where('business_id', $bid)->where('is_transit', false)->whereNull('deleted_at')],
            'supplier_id' => ['nullable', Rule::exists('suppliers', 'id')->where('business_id', $bid)],
            'customer_id' => ['nullable', Rule::exists('customers', 'id')->where('business_id', $bid)],
            'reference' => ['nullable', 'string', 'max:100'],
            'extra_cost' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'notes' => [Rule::requiredIf($dir === 'out'), 'nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:300'],
            'items.*.product_id' => ['required', 'distinct', Rule::exists('products', 'id')->where('business_id', $bid)->where('track_stock', true)->where('has_variants', false)],
            'items.*.unit_id' => ['nullable', 'integer'],
            'items.*.qty' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'items.*.unit_price' => [$dir === 'in' ? 'required' : 'nullable', 'numeric', 'min:0', 'max:9999999999'],
            'items.*.discount' => ['nullable', 'numeric', 'min:0'],
            'items.*.serials' => ['nullable', 'array', 'max:10000'], 'items.*.serials.*' => ['nullable', 'string', 'max:100'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
            'attachments' => ['nullable', 'array', 'max:5'],
            'attachments.*' => ['file', 'max:5120', 'mimes:pdf,jpg,jpeg,png,webp', 'mimetypes:application/pdf,image/jpeg,image/png,image/webp'],
        ], [
            'items.required' => 'Tambahkan minimal satu barang.',
            'items.*.product_id.exists' => 'Produk tidak valid atau tidak dilacak stoknya.',
            'items.*.product_id.distinct' => 'Produk yang sama tercantum dua kali. Gabungkan jumlahnya.',
            'items.*.qty.gt' => 'Jumlah barang harus lebih dari 0.',
            'items.*.unit_price.required' => 'Harga beli / HPP per satuan wajib diisi untuk barang masuk.',
            'notes.required' => 'Alasan / keterangan barang keluar wajib diisi.',
            'date.before_or_equal' => 'Tanggal tidak boleh di masa depan.',
            'attachments.*.mimes' => 'Lampiran harus PDF atau gambar (JPG/PNG/WEBP).',
            'attachments.*.max' => 'Ukuran lampiran maksimal 5 MB.',
        ]);
    }

    private function storeAttachments(Request $request, StockDocument $doc): void
    {
        foreach ($request->file('attachments', []) as $file) {
            $path = $file->storeAs('attachments/'.$doc->business_id, Str::uuid().'.'.$file->extension(), 'local'); // disk privat
            $doc->attachments()->create([
                'original_name' => mb_substr($file->getClientOriginalName(), 0, 191), 'path' => $path,
                'mime' => $file->getMimeType(), 'size' => $file->getSize(), 'uploaded_by' => $request->user()->id,
            ]);
        }
    }

    private function options(string $dir): array
    {
        $opt = fn ($rows) => $rows->map(fn ($r) => ['value' => (string) $r->id, 'label' => $r->name])->values();

        return [
            'sources' => collect($dir === 'in' ? StockDocument::IN_SOURCES : StockDocument::OUT_SOURCES)->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
            'warehouses' => $opt(Warehouse::where('is_active', true)->where('is_transit', false)->orderByDesc('is_default')->orderBy('name')->get(['id', 'name'])),
            'suppliers' => $opt(Supplier::where('is_active', true)->orderBy('name')->get(['id', 'name'])),
            'customers' => $opt(Customer::where('is_active', true)->orderBy('name')->get(['id', 'name'])),
            'statuses' => collect(StockDocument::STATUSES)->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
        ];
    }
}
