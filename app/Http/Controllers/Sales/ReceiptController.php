<?php

namespace App\Http\Controllers\Sales;

use App\Domain\Sales\ReceiptService;
use App\Http\Controllers\Controller;
use App\Models\Receipt;
use App\Models\Sale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Resi: daftar & pelacakan status, halaman scan (kamera/USB/manual), lookup.
 */
class ReceiptController extends Controller
{
    public function __construct(private ReceiptService $service) {}

    public function index(Request $request): Response
    {
        Gate::authorize('receipt.view');
        $f = array_merge(['q' => '', 'status' => ''], $request->only(['q', 'status']));
        $rows = Receipt::with(['sale:id,number,date,total,customer_id,payment_status,status', 'sale.customer:id,name'])
            ->when($f['q'], fn ($w, $q) => $w->where(fn ($s) => $s->where('number', 'like', "%{$q}%")->orWhere('tracking_number', $q)
                ->orWhereHas('sale', fn ($x) => $x->where('number', 'like', "%{$q}%")->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$q}%")))))
            ->when($f['status'], fn ($w, $v) => $w->where('status', $v))
            ->latest('id')->paginate(25)->withQueryString()
            ->through(fn (Receipt $r) => ['id' => $r->id, 'number' => $r->number, 'status' => $r->status, 'status_label' => ReceiptService::STATUSES[$r->status] ?? $r->status,
                'courier' => $r->courier, 'tracking_number' => $r->tracking_number, 'sale_id' => $r->sale_id, 'sale_number' => $r->sale?->number, 'date' => $r->sale?->date,
                'customer' => $r->sale?->customer?->name ?? 'Umum', 'total' => $r->sale?->total, 'updated_at' => $r->updated_at]);

        return Inertia::render('receipts/index', [
            'receipts' => $rows,
            'filters' => $f,
            'statuses' => collect(ReceiptService::STATUSES)->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
        ]);
    }

    public function scan(): Response
    {
        Gate::authorize('receipt.view');

        return Inertia::render('receipts/scan');
    }

    /** Cari transaksi dari hasil scan / ketik: no. resi, no. invoice, no. resi kurir, SKU/barcode produk, atau nama pelanggan. */
    public function lookup(Request $request): JsonResponse
    {
        Gate::authorize('receipt.view');
        $code = trim((string) $request->query('code'));
        if ($code === '') {
            return response()->json(['results' => []]);
        }
        $receipt = Receipt::where('number', $code)->orWhere('token', $code)->orWhere('tracking_number', $code)->first();
        $sales = $receipt ? Sale::whereKey($receipt->sale_id) : Sale::where(fn ($q) => $q->where('number', $code)
            ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$code}%")->orWhere('phone', $code))
            ->orWhereHas('items.product', fn ($p) => $p->where('sku', $code)->orWhereHas('units', fn ($u) => $u->where('barcode', $code))));

        $rows = $sales->with(['customer:id,name', 'receipt:id,sale_id,number,status', 'items.product:id,name', 'items.unit:id,code'])->latest('id')->limit(10)->get()
            ->map(fn (Sale $s) => [
                'id' => $s->id, 'number' => $s->number, 'date' => $s->date, 'customer' => $s->customer?->name ?? 'Umum', 'total' => $s->total, 'status' => $s->status,
                'payment_status' => $s->payment_status, 'balance_due' => $s->balance_due,
                'receipt' => $s->receipt ? ['number' => $s->receipt->number, 'status' => $s->receipt->status, 'status_label' => ReceiptService::STATUSES[$s->receipt->status]] : null,
                'items' => $s->items->map(fn ($i) => ['name' => $i->product?->name, 'qty' => $i->qty, 'unit' => $i->unit?->code, 'subtotal' => $i->subtotal]),
            ]);

        return response()->json(['results' => $rows, 'exact' => (bool) $receipt]);
    }

    public function updateStatus(Request $request, Receipt $receipt): RedirectResponse
    {
        Gate::authorize('receipt.update_status');
        $data = $request->validate([
            'status' => ['required', Rule::in(array_keys(ReceiptService::STATUSES))],
            'note' => ['nullable', 'string', 'max:255'],
            'courier' => ['nullable', 'string', 'max:60'],
            'tracking_number' => ['nullable', 'string', 'max:80'],
        ]);
        $this->service->changeStatus($receipt, $data['status'], $data['note'] ?? null, ['courier' => $data['courier'] ?? null, 'tracking_number' => $data['tracking_number'] ?? null]);

        return back()->with('success', 'Status resi diperbarui menjadi '.ReceiptService::STATUSES[$data['status']].'.');
    }
}
