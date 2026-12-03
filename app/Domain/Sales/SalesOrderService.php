<?php

namespace App\Domain\Sales;

use App\Domain\Accounting\AccountingPoster;
use App\Domain\Accounting\JournalService;
use App\Domain\Audit\AuditLogger;
use App\Domain\Inventory\InventoryException;
use App\Domain\Inventory\InventoryLedger;
use App\Domain\Inventory\MovementInput;
use App\Domain\Settings\NumberSequence;
use App\Domain\Support\CurrentBusiness;
use App\Domain\Support\Dec;
use App\Domain\Support\Tagging;
use App\Domain\Support\TxDate;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\PriceLevel;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\StockMovement;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Alur penjualan B2B (setara Beecloud):
 * Penawaran → (diterima) Sales Order → Pengiriman/DO (boleh sebagian; stok keluar) → Faktur penjualan dari DO (piutang).
 *
 * Saat DO: persediaan berkurang & nilainya dipindah ke "Barang Terkirim Belum Ditagih".
 * Saat faktur: pendapatan & HPP diakui (HPP = nilai barang di DO), stok tidak dikurangi lagi.
 */
class SalesOrderService
{
    public function __construct(private InventoryLedger $ledger, private PricingService $pricing, private SaleService $sales, private JournalService $journal) {}

    // ───────────────────────────── Penawaran & SO ─────────────────────────────

    public function save(string $kind, array $data, ?SalesOrder $doc = null): SalesOrder
    {
        return DB::transaction(function () use ($kind, $data, $doc) {
            if ($doc && ! in_array($doc->status, ['draft', 'sent', 'open', 'pending'], true)) {
                throw new InventoryException('Dokumen ini sudah diproses dan tidak dapat diubah.');
            }
            if ($doc && $doc->kind === 'order' && $doc->items()->where('delivered_qty', '>', 0)->exists()) {
                throw new InventoryException('Sales Order yang sudah dikirim sebagian tidak dapat diubah.');
            }
            $customer = Customer::findOrFail($data['customer_id']);
            $doc ??= new SalesOrder(['kind' => $kind]);
            $doc->fill([
                'customer_id' => $customer->id, 'warehouse_id' => $data['warehouse_id'], 'salesman_id' => $data['salesman_id'] ?? $customer->salesman_id,
                'date' => $data['date'], 'valid_until' => $kind === 'quotation' ? ($data['valid_until'] ?? null) : null,
                'expected_date' => $kind === 'order' ? ($data['expected_date'] ?? null) : null,
                'notes' => $data['notes'] ?? null, 'terms' => $data['terms'] ?? null,
            ] + Tagging::extract($data));
            if (! $doc->exists) {
                $doc->number = NumberSequence::next($kind === 'quotation' ? 'quotation' : 'sales_order');
                $doc->status = $kind === 'quotation' ? 'draft' : 'open';
                $doc->quotation_id = $data['quotation_id'] ?? null;
            }
            $doc->save();
            $this->writeItems($doc, $data['items'], $customer, $data['discount_amount'] ?? 0);
            if ($kind === 'order') {
                $this->applyApproval($doc->fresh());
            }
            AuditLogger::log($doc->wasRecentlyCreated ? 'created' : 'updated', $doc, ($kind === 'quotation' ? 'Penawaran ' : 'Sales Order ')."{$doc->number} disimpan (Rp".number_format((float) $doc->total, 0, ',', '.').')');

            return $doc->fresh('items');
        });
    }

    private function writeItems(SalesOrder $doc, array $items, Customer $customer, mixed $headerDiscount): void
    {
        if ($items === []) {
            throw new InventoryException('Tambahkan minimal satu barang.');
        }
        $user = Auth::user();
        $canPrice = $user?->can('product.update_price') || $user?->can('sale.discount');
        $level = $customer->price_level_id ?? PriceLevel::where('is_default', true)->value('id');
        $products = Product::with('units')->whereIn('id', array_column($items, 'product_id'))->get()->keyBy('id');
        $doc->items()->delete();
        $subtotal = '0';
        $tax = '0';
        $lines = [];
        foreach ($items as $row) {
            $product = $products[$row['product_id']] ?? throw new InventoryException('Produk tidak ditemukan.');
            $unitId = (int) ($row['unit_id'] ?? $product->base_unit_id);
            $qty = Dec::round($row['qty'], 4);
            if (! Dec::isPositive($qty)) {
                throw new InventoryException("Qty {$product->name} harus lebih dari 0.");
            }
            $list = $this->pricing->unitPrice($product, $unitId, $level, $qty);
            $price = $canPrice && isset($row['unit_price']) && $row['unit_price'] !== '' ? Dec::round($row['unit_price'], 2) : $list;
            $disc = $canPrice ? Dec::round($row['discount'] ?? 0, 2) : '0';
            $net = Dec::sub(Dec::mul($qty, $price, 2), $disc, 2);
            if (Dec::isNegative($net)) {
                throw new InventoryException("Diskon {$product->name} melebihi harga.");
            }
            $rate = (string) ($row['tax_rate'] ?? $product->sales_tax_rate);
            $lines[] = ['product_id' => $product->id, 'unit_id' => $unitId, 'qty' => $qty, 'conversion' => $this->pricing->conversion($product, $unitId),
                'unit_price' => $price, 'discount' => $disc, 'tax_rate' => $rate, 'subtotal' => $net];
            $subtotal = Dec::add($subtotal, $net, 2);
        }
        $headerDiscount = $canPrice ? Dec::round($headerDiscount ?: 0, 2) : '0';
        if (Dec::cmp($headerDiscount, $subtotal) > 0) {
            throw new InventoryException('Diskon melebihi subtotal.');
        }
        foreach ($lines as $l) {
            $share = Dec::isZero($subtotal) ? '0' : Dec::div(Dec::mul($headerDiscount, $l['subtotal'], 6), $subtotal, 6);
            $tax = Dec::add($tax, Dec::div(Dec::mul(Dec::sub($l['subtotal'], $share, 6), $l['tax_rate'], 6), 100, 6), 6);
            $doc->items()->create($l);
        }
        $tax = Dec::round($tax, 2);
        $doc->forceFill(['subtotal' => $subtotal, 'discount_amount' => $headerDiscount, 'tax_amount' => $tax,
            'total' => Dec::add(Dec::sub($subtotal, $headerDiscount, 2), $tax, 2)])->save();
    }

    public function setQuotationStatus(SalesOrder $q, string $status, ?string $reason = null): SalesOrder
    {
        if ($q->kind !== 'quotation' || ! in_array($q->status, ['draft', 'sent'], true)) {
            throw new InventoryException('Status penawaran ini tidak bisa diubah.');
        }
        $old = $q->status;
        $q->forceFill(['status' => $status, 'cancel_reason' => $reason])->save();
        AuditLogger::log('updated', $q, "Penawaran {$q->number}: ".SalesOrder::QUOTATION_STATUSES[$status], ['status' => $old], ['status' => $status], $reason);

        return $q;
    }

    /** Penawaran diterima pelanggan → Sales Order (salinan baris & harga). */
    public function convertToOrder(SalesOrder $q, ?string $date = null): SalesOrder
    {
        return DB::transaction(function () use ($q, $date) {
            $q = SalesOrder::whereKey($q->id)->lockForUpdate()->with('items')->firstOrFail();
            if ($q->kind !== 'quotation' || ! in_array($q->status, ['draft', 'sent'], true)) {
                throw new InventoryException('Penawaran ini sudah diproses.');
            }
            if ($q->valid_until && $q->valid_until->isPast() && ! $q->valid_until->isToday()) {
                throw new InventoryException('Penawaran sudah lewat masa berlaku. Perbarui tanggal berlaku atau buat penawaran baru.');
            }
            $so = SalesOrder::create([
                'number' => NumberSequence::next('sales_order'), 'kind' => 'order', 'quotation_id' => $q->id, 'customer_id' => $q->customer_id,
                'warehouse_id' => $q->warehouse_id, 'salesman_id' => $q->salesman_id, 'date' => $date ?? now()->toDateString(),
                'subtotal' => $q->subtotal, 'discount_amount' => $q->discount_amount, 'tax_amount' => $q->tax_amount, 'total' => $q->total,
                'status' => 'open', 'notes' => $q->notes, 'terms' => $q->terms,
                'project_id' => $q->project_id, 'department_id' => $q->department_id, 'tags' => $q->tags,
            ]);
            foreach ($q->items as $i) {
                $so->items()->create($i->only(['product_id', 'unit_id', 'qty', 'conversion', 'unit_price', 'discount', 'tax_rate', 'subtotal']));
            }
            $q->forceFill(['status' => 'accepted'])->save();
            $this->applyApproval($so);
            AuditLogger::log('created', $so, "Sales Order {$so->number} dibuat dari penawaran {$q->number}");

            return $so->fresh('items');
        });
    }

    /**
     * Persetujuan SO (Pengaturan → Penjualan): SO dengan nilai ≥ batas, atau yang membuat piutang pelanggan
     * melewati limit kredit, menunggu persetujuan dan belum bisa dikirim. Pemilik izin sale.approve tidak perlu menunggu.
     */
    private function applyApproval(SalesOrder $so): void
    {
        $business = CurrentBusiness::get();
        if (! $business->setting('sales_order_approval', false) || ! in_array($so->status, ['open', 'pending'], true)) {
            return;
        }
        $reasons = [];
        $threshold = (string) $business->setting('sales_order_approval_threshold', 0);
        if (Dec::cmp($so->total, $threshold) >= 0) {
            $reasons[] = Dec::isPositive($threshold) ? 'nilai SO ≥ Rp'.number_format((float) $threshold, 0, ',', '.') : 'semua SO wajib disetujui';
        }
        $customer = $so->customer;
        if ($customer && Dec::isPositive((string) $customer->credit_limit)) {
            $outstanding = (string) Sale::where('customer_id', $customer->id)->where('status', 'posted')->sum('balance_due');
            if (Dec::cmp(Dec::add($outstanding, $so->total, 2), $customer->credit_limit) > 0) {
                $reasons[] = 'piutang + SO melebihi limit kredit Rp'.number_format((float) $customer->credit_limit, 0, ',', '.');
            }
        }
        $needs = $reasons !== [] && ! Auth::user()?->can('sale.approve');
        $so->forceFill($needs
            ? ['status' => 'pending', 'approval_reason' => ucfirst(implode('; ', $reasons)), 'approved_by' => null, 'approved_at' => null]
            : ['status' => 'open', 'approval_reason' => $reasons ? ucfirst(implode('; ', $reasons)) : null] + ($reasons ? ['approved_by' => Auth::id(), 'approved_at' => now()] : []))->saveQuietly();
    }

    public function approveOrder(SalesOrder $so): SalesOrder
    {
        return DB::transaction(function () use ($so) {
            $so = SalesOrder::whereKey($so->id)->lockForUpdate()->firstOrFail();
            if ($so->status !== 'pending') {
                throw new InventoryException('Sales Order ini tidak sedang menunggu persetujuan.');
            }
            $so->forceFill(['status' => 'open', 'approved_by' => Auth::id(), 'approved_at' => now()])->save();
            AuditLogger::log('updated', $so, "Sales Order {$so->number} disetujui", ['status' => 'pending'], ['status' => 'open'], $so->approval_reason);

            return $so;
        });
    }

    public function cancelOrder(SalesOrder $so, string $reason): SalesOrder
    {
        return DB::transaction(function () use ($so, $reason) {
            $so = SalesOrder::whereKey($so->id)->lockForUpdate()->firstOrFail();
            if ($so->kind !== 'order' || ! in_array($so->status, ['pending', 'open', 'partial'], true)) {
                throw new InventoryException('Sales Order ini tidak bisa dibatalkan.');
            }
            $partial = $so->deliveries()->where('status', '!=', 'void')->exists();
            // yang sudah terkirim tetap berlaku; sisa pesanan ditutup
            $so->forceFill(['status' => $partial ? 'closed' : 'cancelled', 'cancel_reason' => $reason])->save();
            AuditLogger::log('voided', $so, "Sales Order {$so->number} ".($partial ? 'ditutup (sisa dibatalkan)' : 'dibatalkan'), null, null, $reason);

            return $so;
        });
    }

    private function refreshOrderStatus(SalesOrder $so): void
    {
        $so->load('items');
        if (in_array($so->status, ['closed', 'cancelled'], true)) {
            return;
        }
        $any = $so->items->contains(fn ($i) => Dec::isPositive($i->delivered_qty));
        $all = $so->items->every(fn ($i) => Dec::cmp($i->delivered_qty, $i->qty) >= 0);
        $so->forceFill(['status' => $all ? 'delivered' : ($any ? 'partial' : 'open')])->saveQuietly();
    }

    // ───────────────────────────── Pengiriman (DO) ─────────────────────────────

    /** @param array{date: string, items: list<array{sales_order_item_id: int, qty: mixed}>, ship_to?: string, courier?: string, tracking_number?: string, notes?: string} $data */
    public function deliver(SalesOrder $so, array $data): Delivery
    {
        return DB::transaction(function () use ($so, $data) {
            $so = SalesOrder::whereKey($so->id)->lockForUpdate()->with('items.product')->firstOrFail();
            if ($so->kind !== 'order' || ! in_array($so->status, ['open', 'partial'], true)) {
                throw new InventoryException('Sales Order ini tidak dalam status bisa dikirim.');
            }
            $date = TxDate::parse($data['date']);
            $d = Delivery::create([
                'number' => NumberSequence::next('delivery'), 'sales_order_id' => $so->id, 'customer_id' => $so->customer_id,
                'warehouse_id' => $data['warehouse_id'] ?? $so->warehouse_id, 'date' => $date, 'ship_to' => $data['ship_to'] ?? null,
                'courier' => $data['courier'] ?? null, 'tracking_number' => $data['tracking_number'] ?? null, 'notes' => $data['notes'] ?? null, 'status' => 'posted',
            ]);
            $inputs = [];
            $rows = [];
            foreach ($data['items'] as $row) {
                $qty = Dec::round($row['qty'] ?? 0, 4);
                if (! Dec::isPositive($qty)) {
                    continue;
                }
                $item = $so->items->firstWhere('id', (int) $row['sales_order_item_id']) ?? throw new InventoryException('Baris pesanan tidak ditemukan.');
                $remaining = Dec::sub($item->qty, $item->delivered_qty, 4);
                if (Dec::cmp($qty, $remaining) > 0) {
                    throw new InventoryException("Qty kirim {$item->product->name} melebihi sisa pesanan (".rtrim(rtrim($remaining, '0'), '.').').');
                }
                $base = Dec::mul($qty, $item->conversion, 4);
                $di = DeliveryItem::create(['delivery_id' => $d->id, 'sales_order_item_id' => $item->id, 'product_id' => $item->product_id, 'unit_id' => $item->unit_id,
                    'qty' => $qty, 'conversion' => $item->conversion, 'base_qty' => $base]);
                foreach ($this->sales->stockComponents($item->product, $base) as [$pid, $q]) {
                    $inputs[] = new MovementInput($pid, $d->warehouse_id, 'out', 'delivery', $q, null, date: $date, reference: $d, referenceNumber: $d->number, reason: "Kirim ke {$so->customer?->name} ({$so->number})");
                    $rows[] = $di;
                }
                $item->update(['delivered_qty' => Dec::add($item->delivered_qty, $qty, 4)]);
            }
            if ($inputs === []) {
                throw new InventoryException('Isi qty barang yang dikirim.');
            }
            $cost = '0';
            $perItem = [];
            foreach ($this->ledger->post($inputs) as $k => $m) {
                $perItem[$rows[$k]->id] = Dec::add($perItem[$rows[$k]->id] ?? '0', $m->total_cost, 2);
                $cost = Dec::add($cost, $m->total_cost, 2);
            }
            foreach ($perItem as $id => $c) {
                DeliveryItem::whereKey($id)->update(['cogs' => $c]);
            }
            $d->forceFill(['cost_amount' => $cost])->saveQuietly();
            app(AccountingPoster::class)->delivery($d);
            $this->refreshOrderStatus($so);
            AuditLogger::log('posted', $d, "Pengiriman {$d->number} untuk {$so->number}");

            return $d->fresh('items');
        });
    }

    public function voidDelivery(Delivery $d, string $reason): Delivery
    {
        return DB::transaction(function () use ($d, $reason) {
            $d = Delivery::whereKey($d->id)->lockForUpdate()->with('items')->firstOrFail();
            if ($d->status !== 'posted') {
                throw new InventoryException($d->status === 'invoiced' ? 'Pengiriman sudah ditagih. Batalkan fakturnya dulu.' : 'Pengiriman ini sudah dibatalkan.');
            }
            foreach (StockMovement::where('reference_type', $d->getMorphClass())->where('reference_id', $d->id)->whereNull('reversal_of_id')->where('is_reversed', false)->get() as $m) {
                $this->ledger->reverse($m, "Batal {$d->number}: {$reason}");
            }
            foreach ($d->items as $i) {
                $soItem = SalesOrderItem::lockForUpdate()->find($i->sales_order_item_id);
                $soItem?->update(['delivered_qty' => Dec::sub($soItem->delivered_qty, $i->qty, 4)]);
            }
            $this->journal->reverseFor($d, $reason);
            $d->forceFill(['status' => 'void', 'voided_by' => Auth::id(), 'voided_at' => now(), 'void_reason' => $reason])->saveQuietly();
            $this->refreshOrderStatus(SalesOrder::find($d->sales_order_id));
            AuditLogger::log('voided', $d, "Pengiriman {$d->number} dibatalkan", ['status' => 'posted'], ['status' => 'void'], $reason);

            return $d;
        });
    }

    /** Faktur penjualan dari pengiriman: harga & pajak sesuai Sales Order, HPP sesuai nilai barang yang dikirim. */
    public function invoice(Delivery $d, array $data = []): Sale
    {
        return DB::transaction(function () use ($d, $data) {
            $d = Delivery::whereKey($d->id)->lockForUpdate()->with(['items.orderItem', 'order'])->firstOrFail();
            if ($d->status !== 'posted') {
                throw new InventoryException($d->status === 'invoiced' ? 'Pengiriman ini sudah ditagih.' : 'Pengiriman ini sudah dibatalkan.');
            }
            $so = $d->order;
            $items = [];
            $lineSum = '0';
            foreach ($d->items as $i) {
                $o = $i->orderItem;
                $disc = Dec::isZero($o->qty) ? '0' : Dec::div(Dec::mul($o->discount, $i->qty, 6), $o->qty, 2); // diskon baris proporsional
                $items[] = ['product_id' => $i->product_id, 'unit_id' => $i->unit_id, 'qty' => $i->qty, 'unit_price' => $o->unit_price, 'discount' => $disc,
                    'tax_rate' => $o->tax_rate, 'cogs' => $i->cogs];
                $lineSum = Dec::add($lineSum, Dec::sub(Dec::mul($i->qty, $o->unit_price, 2), $disc, 2), 2);
            }
            // diskon nota SO dibagi proporsional ke tiap pengiriman
            $headerDisc = Dec::isZero($so->subtotal) ? '0' : Dec::div(Dec::mul($so->discount_amount, $lineSum, 6), $so->subtotal, 2);
            $sale = $this->sales->create([
                'source' => 'invoice', 'warehouse_id' => $d->warehouse_id, 'customer_id' => $d->customer_id, 'salesman_id' => $so->salesman_id,
                'date' => $data['date'] ?? $d->date->toDateString(), 'due_date' => $data['due_date'] ?? null, 'discount_amount' => $headerDisc,
                'items' => $items, 'payments' => $data['payments'] ?? [], 'notes' => trim("Faktur dari {$d->number} / {$so->number}. ".($data['notes'] ?? '')),
                '_from_order' => true, '_delivery_id' => $d->id, '_sales_order_id' => $so->id,
                'project_id' => $so->project_id, 'department_id' => $so->department_id, 'tags' => $so->tags,
            ]);
            $d->forceFill(['status' => 'invoiced', 'sale_id' => $sale->id])->saveQuietly();

            return $sale;
        });
    }
}
