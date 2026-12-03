<?php

namespace App\Http\Controllers\Inventory;

use App\Domain\Inventory\StockRequestService;
use App\Domain\Support\CurrentBusiness;
use App\Http\Controllers\Controller;
use App\Models\StockRequest;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Permintaan barang antar gudang/cabang. */
class StockRequestController extends Controller
{
    public function __construct(private StockRequestService $service) {}

    public function index(Request $request): Response
    {
        Gate::authorize('inventory.view');
        $f = array_merge(['status' => '', 'warehouse_id' => ''], array_filter($request->only(['status', 'warehouse_id'])));
        $u = $request->user();
        $rows = StockRequest::with(['items.product:id,sku,name,base_unit_id', 'items.product.baseUnit:id,code', 'warehouse:id,name', 'sourceWarehouse:id,name',
            'transfer:id,number,status', 'creator:id,name', 'approver:id,name'])
            ->when($f['status'], fn ($w, $v) => $w->where('status', $v))->when($f['warehouse_id'], fn ($w, $v) => $w->where('warehouse_id', $v))
            ->orderByRaw("status = 'submitted' desc")->latest('date')->latest('id')->paginate(20)->withQueryString();
        // stok di setiap gudang untuk barang yang diminta (membantu memilih gudang pemasok)
        $stock = WarehouseStock::whereIn('product_id', $rows->getCollection()->flatMap(fn ($r) => $r->items->pluck('product_id'))->unique())
            ->where('qty', '>', 0)->get(['product_id', 'warehouse_id', 'qty'])->groupBy('product_id');

        return Inertia::render('inventory/requests', [
            'rows' => $rows->through(fn (StockRequest $r) => ['id' => $r->id, 'number' => $r->number, 'date' => $r->date, 'needed_date' => $r->needed_date,
                'warehouse' => $r->warehouse?->only(['id', 'name']), 'source' => $r->sourceWarehouse?->name, 'status' => $r->status, 'status_label' => StockRequest::STATUSES[$r->status],
                'notes' => $r->notes, 'reject_reason' => $r->reject_reason, 'creator' => $r->creator?->name, 'approver' => $r->approver?->name, 'approved_at' => $r->approved_at,
                'transfer' => $r->transfer?->only(['id', 'number', 'status']),
                'items' => $r->items->map(fn ($i) => ['id' => $i->id, 'product_id' => $i->product_id, 'name' => $i->product?->name, 'sku' => $i->product?->sku,
                    'unit' => $i->product?->baseUnit?->code, 'qty' => $i->qty, 'approved_qty' => $i->approved_qty, 'notes' => $i->notes,
                    'stock' => ($stock[$i->product_id] ?? collect())->mapWithKeys(fn ($s) => [(string) $s->warehouse_id => $s->qty])]),
                'can' => [
                    'submit' => $r->status === 'draft' && $u->can('inventory.transfer'),
                    'cancel' => in_array($r->status, ['draft', 'submitted', 'rejected'], true) && $u->can('inventory.transfer'),
                    'approve' => $r->status === 'submitted' && $u->can('inventory.transfer_approve'),
                ]]),
            'filters' => $f,
            'warehouses' => Warehouse::where('is_transit', false)->where('is_active', true)->orderByDesc('is_default')->orderBy('name')->get(['id', 'name'])
                ->map(fn ($w) => ['value' => (string) $w->id, 'label' => $w->name]),
            'statuses' => collect(StockRequest::STATUSES)->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
            'can' => ['create' => $u->can('inventory.transfer')],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('inventory.transfer');
        $bid = CurrentBusiness::id();
        $data = $request->validate([
            'date' => ['required', 'date'], 'needed_date' => ['nullable', 'date', 'after_or_equal:date'],
            'warehouse_id' => ['required', Rule::exists('warehouses', 'id')->where('business_id', $bid)->where('is_transit', false)],
            'notes' => ['nullable', 'string', 'max:255'], 'submit' => ['boolean'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.product_id' => ['required', Rule::exists('products', 'id')->where('business_id', $bid)],
            'items.*.qty' => ['required', 'numeric', 'gt:0', 'max:99999999'], 'items.*.notes' => ['nullable', 'string', 'max:255'],
        ], ['items.required' => 'Tambahkan barang yang diminta.', 'warehouse_id.required' => 'Pilih gudang/cabang yang meminta.']);
        $req = $this->service->save($data);

        return back()->with('success', "Permintaan {$req->number} ".($req->status === 'submitted' ? 'diajukan.' : 'disimpan sebagai draft.'));
    }

    public function action(Request $request, StockRequest $stockRequest, string $action): RedirectResponse
    {
        if ($action === 'approve') {
            Gate::authorize('inventory.transfer_approve');
            $d = $request->validate([
                'source_warehouse_id' => ['required', Rule::exists('warehouses', 'id')->where('business_id', CurrentBusiness::id())->where('is_transit', false)],
                'qty' => ['array'], 'qty.*' => ['numeric', 'min:0'],
            ], ['source_warehouse_id.required' => 'Pilih gudang yang mengirim barang.']);
            $req = $this->service->approve($stockRequest, (int) $d['source_warehouse_id'], $d['qty'] ?? []);

            return redirect()->route('inventory.transfers.show', $req->stock_transfer_id)->with('success', 'Disetujui. Transfer dibuat — kirim barangnya dari gudang pemasok.');
        }
        if ($action === 'reject') {
            Gate::authorize('inventory.transfer_approve');
            $this->service->reject($stockRequest, $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']], ['reason.required' => 'Isi alasan penolakan.'])['reason']);

            return back()->with('success', 'Permintaan ditolak.');
        }
        Gate::authorize('inventory.transfer');
        $action === 'submit' ? $this->service->submit($stockRequest) : $this->service->cancel($stockRequest);

        return back()->with('success', $action === 'submit' ? 'Permintaan diajukan.' : 'Permintaan dibatalkan.');
    }
}
