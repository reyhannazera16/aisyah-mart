<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Models\PurchaseReturn;
use App\Models\SalesReturn;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Daftar retur tersendiri (seperti tab Retur di Beecloud). Retur tetap dibuat dari halaman faktur asalnya,
 * karena barang & harga harus mengacu ke baris faktur yang dikembalikan.
 */
class ReturnListController extends Controller
{
    public function sales(Request $request): Response
    {
        Gate::authorize('sale.view');
        $f = $this->filters($request);
        $rows = SalesReturn::with(['sale:id,number,customer_id', 'sale.customer:id,name', 'cashAccount:id,name', 'creator:id,name'])->withCount('items')
            ->when($f['q'], fn ($w, $q) => $w->where(fn ($s) => $s->where('number', 'like', "%{$q}%")->orWhere('reason', 'like', "%{$q}%")
                ->orWhereHas('sale', fn ($x) => $x->where('number', 'like', "%{$q}%")->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$q}%")))))
            ->when($f['settlement'], fn ($w, $v) => $w->where('settlement', $v))
            ->when($f['from'], fn ($w, $v) => $w->whereDate('date', '>=', $v))->when($f['to'], fn ($w, $v) => $w->whereDate('date', '<=', $v))
            ->latest('date')->latest('id')->paginate(25)->withQueryString()
            ->through(fn (SalesReturn $r) => ['id' => $r->id, 'number' => $r->number, 'date' => $r->date, 'invoice' => $r->sale?->number, 'invoice_url' => "/sales/{$r->sale_id}",
                'party' => $r->sale?->customer?->name ?? 'Pelanggan umum', 'reason' => $r->reason, 'items' => $r->items_count, 'total' => $r->total,
                'settlement' => $r->settlement === 'refund' ? 'Uang dikembalikan'.($r->cashAccount ? " ({$r->cashAccount->name})" : '') : 'Potong piutang', 'user' => $r->creator?->name]);

        return Inertia::render('sales/returns', [
            'type' => 'sale', 'rows' => $rows, 'filters' => $f,
            'total' => (string) SalesReturn::when($f['from'], fn ($w, $v) => $w->whereDate('date', '>=', $v))->when($f['to'], fn ($w, $v) => $w->whereDate('date', '<=', $v))->sum('total'),
            'settlements' => [['value' => 'refund', 'label' => 'Uang dikembalikan'], ['value' => 'reduce_receivable', 'label' => 'Potong piutang']],
        ]);
    }

    public function purchases(Request $request): Response
    {
        Gate::authorize('purchase.view');
        $f = $this->filters($request);
        $rows = PurchaseReturn::with(['invoice:id,number', 'supplier:id,name', 'creator:id,name'])->withCount('items')
            ->when($f['q'], fn ($w, $q) => $w->where(fn ($s) => $s->where('number', 'like', "%{$q}%")->orWhere('reason', 'like', "%{$q}%")
                ->orWhereHas('invoice', fn ($x) => $x->where('number', 'like', "%{$q}%"))->orWhereHas('supplier', fn ($c) => $c->where('name', 'like', "%{$q}%"))))
            ->when($f['settlement'], fn ($w, $v) => $w->where('settlement', $v))
            ->when($f['from'], fn ($w, $v) => $w->whereDate('date', '>=', $v))->when($f['to'], fn ($w, $v) => $w->whereDate('date', '<=', $v))
            ->latest('date')->latest('id')->paginate(25)->withQueryString()
            ->through(fn (PurchaseReturn $r) => ['id' => $r->id, 'number' => $r->number, 'date' => $r->date, 'invoice' => $r->invoice?->number,
                'invoice_url' => "/purchases/invoices/{$r->purchase_invoice_id}", 'party' => $r->supplier?->name, 'reason' => $r->reason, 'items' => $r->items_count, 'total' => $r->total,
                'settlement' => $r->settlement === 'refund' ? 'Uang dikembalikan supplier' : 'Potong hutang', 'user' => $r->creator?->name]);

        return Inertia::render('sales/returns', [
            'type' => 'purchase', 'rows' => $rows, 'filters' => $f,
            'total' => (string) PurchaseReturn::when($f['from'], fn ($w, $v) => $w->whereDate('date', '>=', $v))->when($f['to'], fn ($w, $v) => $w->whereDate('date', '<=', $v))->sum('total'),
            'settlements' => [['value' => 'refund', 'label' => 'Uang dikembalikan'], ['value' => 'reduce_payable', 'label' => 'Potong hutang']],
        ]);
    }

    private function filters(Request $request): array
    {
        $date = fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : '';

        return ['q' => trim((string) $request->query('q', '')), 'settlement' => (string) $request->query('settlement', ''),
            'from' => $date($request->query('from')), 'to' => $date($request->query('to'))];
    }
}
