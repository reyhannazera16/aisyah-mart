<?php

namespace App\Http\Controllers\Inventory;

use App\Domain\Inventory\StockTransferService;
use App\Domain\Support\CurrentBusiness;
use App\Http\Controllers\Controller;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class StockTransferController extends Controller
{
    public function __construct(private StockTransferService $service) {}

    public function index(Request $request): Response
    {
        Gate::authorize('inventory.view');
        $f = array_merge(['q' => '', 'status' => ''], $request->only(['q', 'status']));
        $rows = StockTransfer::with(['fromWarehouse:id,name', 'toWarehouse:id,name'])->withCount('items')
            ->when($f['q'], fn ($w, $q) => $w->where('number', 'like', "%{$q}%"))
            ->when($f['status'], fn ($w, $v) => $w->where('status', $v))
            ->latest('id')->paginate(20)->withQueryString()
            ->through(fn (StockTransfer $t) => ['id' => $t->id, 'number' => $t->number, 'date' => $t->date, 'from' => $t->fromWarehouse?->name, 'to' => $t->toWarehouse?->name,
                'items_count' => $t->items_count, 'status' => $t->status, 'status_label' => StockTransfer::STATUSES[$t->status] ?? $t->status]);

        return Inertia::render('inventory/transfers/index', [
            'transfers' => $rows,
            'filters' => $f,
            'statuses' => collect(StockTransfer::STATUSES)->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
            'can' => ['create' => $request->user()->can('inventory.transfer')],
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('inventory.transfer');

        return Inertia::render('inventory/transfers/form', ['transfer' => null, 'warehouses' => $this->warehouses()]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('inventory.transfer');
        $t = $this->service->save($this->validated($request), null, $request->boolean('submit'));

        return redirect()->route('inventory.transfers.show', $t)->with('success', $t->status === 'draft' ? "{$t->number} disimpan sebagai draft." : "{$t->number} diajukan.");
    }

    public function edit(StockTransfer $transfer): Response|RedirectResponse
    {
        Gate::authorize('inventory.transfer');
        if ($transfer->status !== 'draft') {
            return redirect()->route('inventory.transfers.show', $transfer)->with('error', 'Transfer yang sudah diajukan tidak dapat diubah.');
        }

        return Inertia::render('inventory/transfers/form', ['transfer' => $transfer->load('items.product:id,sku,name'), 'warehouses' => $this->warehouses()]);
    }

    public function update(Request $request, StockTransfer $transfer): RedirectResponse
    {
        Gate::authorize('inventory.transfer');
        $t = $this->service->save($this->validated($request), $transfer, $request->boolean('submit'));

        return redirect()->route('inventory.transfers.show', $t)->with('success', 'Transfer disimpan.');
    }

    public function show(Request $request, StockTransfer $transfer): Response
    {
        Gate::authorize('inventory.view');
        $transfer->load(['items.product:id,sku,name,base_unit_id', 'items.product.baseUnit:id,code', 'fromWarehouse:id,name', 'toWarehouse:id,name']);
        $users = User::whereIn('id', collect(['created', 'requested', 'approved', 'shipped', 'received', 'completed', 'cancelled'])
            ->map(fn ($s) => $transfer->{"{$s}_by"})->filter())->pluck('name', 'id');
        $available = WarehouseStock::where('warehouse_id', $transfer->from_warehouse_id)->whereIn('product_id', $transfer->items->pluck('product_id'))->pluck('qty', 'product_id');

        $timeline = collect([
            ['step' => 'created', 'label' => 'Dibuat'], ['step' => 'requested', 'label' => 'Diajukan'], ['step' => 'approved', 'label' => 'Disetujui'],
            ['step' => 'shipped', 'label' => 'Dikirim dari gudang asal'], ['step' => 'received', 'label' => 'Diterima gudang tujuan'],
            ['step' => 'completed', 'label' => 'Selesai & rekonsiliasi'], ['step' => 'cancelled', 'label' => $transfer->status === 'rejected' ? 'Ditolak' : 'Dibatalkan'],
        ])->map(fn ($s) => $s + [
            'at' => $s['step'] === 'created' ? $transfer->created_at : $transfer->{"{$s['step']}_at"},
            'by' => $users[$transfer->{"{$s['step']}_by"}] ?? null,
        ])->filter(fn ($s) => $s['at'])->values();

        return Inertia::render('inventory/transfers/show', [
            'transfer' => array_merge($transfer->toArray(), [
                'status_label' => StockTransfer::STATUSES[$transfer->status] ?? $transfer->status,
                'items' => $transfer->items->map(fn ($i) => array_merge($i->toArray(), ['available' => (string) ($available[$i->product_id] ?? 0), 'unit' => $i->product?->baseUnit?->code])),
            ]),
            'timeline' => $timeline,
            'movements' => StockMovement::where('reference_type', $transfer->getMorphClass())->where('reference_id', $transfer->id)
                ->with(['product:id,name', 'warehouse:id,name'])->orderBy('id')->get()
                ->map(fn ($m) => ['id' => $m->id, 'date' => $m->date, 'product' => $m->product?->name, 'warehouse' => $m->warehouse?->name, 'direction' => $m->direction, 'type' => $m->typeLabel(), 'qty' => $m->qty, 'reason' => $m->reason]),
            'can' => [
                'edit' => $transfer->status === 'draft' && $request->user()->can('inventory.transfer'),
                'submit' => $transfer->status === 'draft' && $request->user()->can('inventory.transfer'),
                'approve' => $transfer->status === 'requested' && $request->user()->can('inventory.transfer_approve'),
                'ship' => $transfer->status === 'approved' && $request->user()->can('inventory.transfer'),
                'receive' => $transfer->status === 'in_transit' && $request->user()->can('inventory.transfer'),
                'reconcile' => $transfer->status === 'received' && $request->user()->can('inventory.transfer_approve'),
                'cancel' => in_array($transfer->status, ['draft', 'requested', 'approved'], true) && $request->user()->can('inventory.transfer'),
            ],
        ]);
    }

    public function action(Request $request, StockTransfer $transfer, string $action): RedirectResponse
    {
        $messages = [
            'submit' => 'Transfer diajukan.', 'approve' => 'Transfer disetujui. Gudang asal dapat mengirim barang.', 'reject' => 'Transfer ditolak.',
            'cancel' => 'Transfer dibatalkan.', 'ship' => 'Barang dikirim. Stok gudang asal berkurang, barang tercatat dalam perjalanan.',
            'receive' => 'Penerimaan dicatat. Stok gudang tujuan bertambah.', 'reconcile' => 'Selisih direkonsiliasi. Transfer selesai.',
        ];
        match ($action) {
            'submit' => Gate::authorize('inventory.transfer') && $this->service->submit($transfer),
            'approve' => Gate::authorize('inventory.transfer_approve') && $this->service->approve($transfer),
            'reject' => Gate::authorize('inventory.transfer_approve') && $this->service->reject($transfer, $this->reason($request)),
            'cancel' => Gate::authorize('inventory.transfer') && $this->service->cancel($transfer, $this->reason($request)),
            'ship' => Gate::authorize('inventory.transfer') && $this->service->ship($transfer, $this->qtyMap($request, 'qty_sent')),
            'receive' => Gate::authorize('inventory.transfer') && $this->service->receive($transfer, $this->qtyMap($request, 'qty_received')),
            'reconcile' => Gate::authorize('inventory.transfer_approve') && $this->service->reconcile($transfer, $request->validate([
                'actions' => ['required', 'array'], 'actions.*' => [Rule::in(['write_off', 'return_to_source'])], 'note' => ['required', 'string', 'min:5', 'max:255'],
            ], ['note.required' => 'Catatan rekonsiliasi wajib diisi.'])['actions'], (string) $request->input('note')),
            default => abort(404),
        };

        return back()->with('success', $messages[$action]);
    }

    private function reason(Request $request): string
    {
        return $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']], ['reason.required' => 'Alasan wajib diisi.', 'reason.min' => 'Alasan minimal 5 karakter.'])['reason'];
    }

    private function qtyMap(Request $request, string $field): array
    {
        $data = $request->validate([$field => ['required', 'array'], "{$field}.*" => ['required', 'numeric', 'min:0']]);

        return array_map('strval', $data[$field]);
    }

    private function validated(Request $request): array
    {
        $bid = CurrentBusiness::id();
        $wh = Rule::exists('warehouses', 'id')->where('business_id', $bid)->where('is_transit', false)->whereNull('deleted_at');

        return $request->validate([
            'date' => ['required', 'date'],
            'from_warehouse_id' => ['required', $wh],
            'to_warehouse_id' => ['required', 'different:from_warehouse_id', $wh],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:300'],
            'items.*.product_id' => ['required', 'distinct', Rule::exists('products', 'id')->where('business_id', $bid)->where('track_stock', true)->where('has_variants', false)],
            'items.*.qty' => ['required', 'numeric', 'gt:0'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
        ], [
            'to_warehouse_id.different' => 'Gudang tujuan harus berbeda dari gudang asal.',
            'items.required' => 'Tambahkan minimal satu barang.',
            'items.*.qty.gt' => 'Jumlah transfer harus lebih dari 0.',
            'items.*.product_id.distinct' => 'Produk yang sama tercantum dua kali.',
        ]);
    }

    private function warehouses()
    {
        return Warehouse::where('is_active', true)->where('is_transit', false)->orderBy('name')->get(['id', 'name'])->map(fn ($w) => ['value' => (string) $w->id, 'label' => $w->name]);
    }
}
