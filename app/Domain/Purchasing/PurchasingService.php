<?php

namespace App\Domain\Purchasing;

use App\Domain\Accounting\AccountingPoster;
use App\Domain\Accounting\JournalService;
use App\Domain\Audit\AuditLogger;
use App\Domain\Finance\CashLedger;
use App\Domain\Inventory\InventoryException;
use App\Domain\Inventory\InventoryLedger;
use App\Domain\Inventory\MovementInput;
use App\Domain\Inventory\SerialTracker;
use App\Domain\Settings\NumberSequence;
use App\Domain\Support\CurrentBusiness;
use App\Domain\Support\Dec;
use App\Domain\Support\TxDate;
use App\Models\GoodsReceipt;
use App\Models\Product;
use App\Models\ProductPriceHistory;
use App\Models\ProductSupplier;
use App\Models\ProductUnit;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseReturn;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Alur pembelian:
 * PO (draft → disetujui) → Penerimaan barang (boleh sebagian; stok + HPP via ledger)
 * → Faktur pembelian otomatis (hutang, jatuh tempo sesuai termin) → Pembayaran (boleh sebagian) → Retur.
 * HPP = harga beli − diskon + alokasi biaya tambahan, TANPA PPN masukan (PPN dicatat terpisah).
 */
class PurchasingService
{
    public function __construct(private InventoryLedger $ledger, private CashLedger $cash) {}

    // ------------------------------- Purchase Order -------------------------------

    public function savePo(array $data, ?PurchaseOrder $po = null): PurchaseOrder
    {
        return DB::transaction(function () use ($data, $po) {
            if ($po && $po->status !== 'draft') {
                throw new InventoryException('PO yang sudah disetujui tidak dapat diubah.');
            }
            $po ??= new PurchaseOrder;
            $po->fill(['supplier_id' => $data['supplier_id'], 'warehouse_id' => $data['warehouse_id'], 'date' => $data['date'], 'expected_date' => $data['expected_date'] ?? null, 'notes' => $data['notes'] ?? null]);
            if (! $po->exists) {
                $po->number = NumberSequence::next('purchase_order');
                $po->status = 'draft';
            }
            $po->save();
            $po->items()->delete();
            $subtotal = '0';
            $tax = '0';
            $products = Product::whereIn('id', array_column($data['items'], 'product_id'))->get()->keyBy('id');
            foreach ($data['items'] as $row) {
                $product = $products[$row['product_id']];
                $unitId = (int) ($row['unit_id'] ?? $product->base_unit_id);
                $line = Dec::sub(Dec::mul($row['qty'], $row['unit_price'], 4), $row['discount'] ?? 0, 2);
                $rate = (string) ($row['tax_rate'] ?? $product->purchase_tax_rate);
                $po->items()->create([
                    'product_id' => $product->id, 'unit_id' => $unitId, 'qty' => $row['qty'], 'conversion' => $this->conversion($product, $unitId),
                    'unit_price' => $row['unit_price'], 'discount' => $row['discount'] ?? 0, 'tax_rate' => $rate, 'subtotal' => $line,
                ]);
                $subtotal = Dec::add($subtotal, $line, 2);
                $tax = Dec::add($tax, Dec::div(Dec::mul($line, $rate, 6), 100, 2), 2);
            }
            $po->forceFill(['subtotal' => $subtotal, 'tax_amount' => $tax, 'total' => Dec::add($subtotal, $tax, 2)])->saveQuietly();
            if (! empty($data['submit'])) {
                $this->approvePo($po, auto: true);
            }

            return $po->fresh('items');
        });
    }

    public function approvePo(PurchaseOrder $po, bool $auto = false): PurchaseOrder
    {
        $needApproval = CurrentBusiness::get()->setting('purchase_approval', false);
        if ($auto && $needApproval && ! Auth::user()->can('purchase.approve')) {
            return $po; // tetap draft, menunggu persetujuan
        }
        if (! $auto && ! Auth::user()->can('purchase.approve')) {
            throw new InventoryException('Anda tidak berwenang menyetujui PO.');
        }

        return DB::transaction(function () use ($po) {
            $po = PurchaseOrder::whereKey($po->id)->lockForUpdate()->firstOrFail();
            if ($po->status !== 'draft') {
                throw new InventoryException('PO ini sudah diproses.');
            }
            $po->forceFill(['status' => 'approved', 'approved_by' => Auth::id(), 'approved_at' => now()])->saveQuietly();
            AuditLogger::log('updated', $po, "PO {$po->number} disetujui", ['status' => 'draft'], ['status' => 'approved']);

            return $po;
        });
    }

    public function cancelPo(PurchaseOrder $po, string $reason): PurchaseOrder
    {
        return DB::transaction(function () use ($po, $reason) {
            $po = PurchaseOrder::whereKey($po->id)->lockForUpdate()->firstOrFail();
            if (! in_array($po->status, ['draft', 'approved', 'partial'], true)) {
                throw new InventoryException('PO ini tidak dapat dibatalkan.');
            }
            $old = $po->status;
            // PO yang sudah diterima sebagian: sisa ditutup, penerimaan tetap berlaku
            $po->forceFill(['status' => $old === 'partial' ? 'closed' : 'cancelled', 'cancel_reason' => $reason])->saveQuietly();
            AuditLogger::log('updated', $po, "PO {$po->number} ".($old === 'partial' ? 'ditutup' : 'dibatalkan'), ['status' => $old], ['status' => $po->status], $reason);

            return $po;
        });
    }

    // ------------------------------- Penerimaan barang -------------------------------

    /**
     * Terima barang (dari PO atau langsung). Membuat movement stok, faktur pembelian, dan hutang.
     *
     * @return array{0: GoodsReceipt, 1: list<string>} [penerimaan, peringatan]
     */
    public function receive(array $data): array
    {
        return DB::transaction(function () use ($data) {
            $warnings = [];
            $po = ! empty($data['purchase_order_id']) ? PurchaseOrder::whereKey($data['purchase_order_id'])->lockForUpdate()->with('items')->firstOrFail() : null;
            if ($po && ! in_array($po->status, ['approved', 'partial'], true)) {
                throw new InventoryException($po->status === 'draft' ? 'PO belum disetujui.' : 'PO sudah selesai/dibatalkan.');
            }
            $supplier = Supplier::findOrFail($po?->supplier_id ?? $data['supplier_id']);
            $date = TxDate::parse($data['date']);

            $gr = GoodsReceipt::create([
                'number' => NumberSequence::next('goods_receipt'), 'purchase_order_id' => $po?->id, 'supplier_id' => $supplier->id,
                'warehouse_id' => $data['warehouse_id'] ?? $po?->warehouse_id, 'date' => $date, 'supplier_delivery_number' => $data['supplier_delivery_number'] ?? null,
                'extra_cost' => $data['extra_cost'] ?? 0, 'notes' => $data['notes'] ?? null,
            ]);
            $gr->forceFill(['status' => 'posted'])->saveQuietly();

            $poItems = $po ? $po->items->keyBy('id') : collect();
            $products = Product::whereIn('id', array_column($data['items'], 'product_id'))->get()->keyBy('id');
            $lines = [];
            foreach ($data['items'] as $row) {
                if (! Dec::isPositive($row['qty'] ?? 0)) {
                    continue;
                }
                $product = $products[$row['product_id']] ?? throw new InventoryException('Produk tidak ditemukan.');
                $poItem = ! empty($row['purchase_order_item_id']) ? ($poItems[$row['purchase_order_item_id']] ?? throw new InventoryException('Baris PO tidak valid.')) : null;
                $unitId = (int) ($poItem?->unit_id ?? $row['unit_id'] ?? $product->base_unit_id);
                $conversion = $poItem ? (string) $poItem->conversion : $this->conversion($product, $unitId);
                $price = (string) ($row['unit_price'] ?? $poItem?->unit_price ?? 0);
                if (! Dec::isPositive($price) && ! CurrentBusiness::get()->setting('purchase_allow_zero_price', false)) {
                    throw new InventoryException("Harga beli {$product->name} masih Rp0.");
                }
                if ($poItem) {
                    $remaining = Dec::sub($poItem->qty, $poItem->received_qty);
                    if (Dec::cmp($row['qty'], $remaining) > 0) {
                        if (empty($data['allow_over'])) {
                            throw new InventoryException("Qty diterima {$product->name} ({$row['qty']}) melebihi sisa PO ({$remaining}). Centang \"terima kelebihan\" bila memang disetujui.");
                        }
                        $warnings[] = "{$product->name}: diterima {$row['qty']}, melebihi sisa PO {$remaining}.";
                    }
                    $poItem->update(['received_qty' => Dec::add($poItem->received_qty, $row['qty'])]);
                }
                $discount = (string) ($row['discount'] ?? ($poItem ? Dec::mul(Dec::div($poItem->discount, $poItem->qty, 6), $row['qty'], 2) : 0));
                $lines[] = [
                    'purchase_order_item_id' => $poItem?->id, 'product_id' => $product->id, 'unit_id' => $unitId, 'qty' => Dec::round($row['qty'], 4), 'conversion' => $conversion,
                    'base_qty' => Dec::mul($row['qty'], $conversion, 4), 'unit_price' => $price, 'discount' => Dec::round($discount, 2),
                    'tax_rate' => (string) ($row['tax_rate'] ?? $poItem?->tax_rate ?? $product->purchase_tax_rate), 'net' => Dec::sub(Dec::mul($row['qty'], $price, 4), $discount, 2),
                    // wadah kosong (tabung/galon) yang diserahkan ke supplier; default = sejumlah barang isi yang diterima
                    'container_returned' => $product->container_product_id
                        ? Dec::round(isset($row['container_return']) && $row['container_return'] !== '' ? $row['container_return'] : Dec::mul($row['qty'], $conversion, 4), 4) : '0',
                ];
            }
            if ($lines === []) {
                throw new InventoryException('Isi qty barang yang diterima.');
            }

            // alokasi biaya tambahan proporsional nilai → HPP
            $extra = Dec::round($gr->extra_cost, 2);
            $base = Dec::sum(array_column($lines, 'net'));
            $allocated = '0';
            foreach ($lines as $i => &$l) {
                $share = $i === array_key_last($lines) ? Dec::sub($extra, $allocated, 2) : (Dec::isZero($base) ? '0' : Dec::div(Dec::mul($extra, $l['net'], 6), $base, 2));
                $allocated = Dec::add($allocated, $share, 2);
                $l['extra_cost'] = $share;
                $l['total_cost'] = Dec::add($l['net'], $share, 2);
                $l['unit_cost'] = Dec::div($l['total_cost'], $l['base_qty'], 4);
            }
            unset($l);

            $inputs = [];
            $grItems = [];
            $serialPool = SerialTracker::pool($data['items']);
            foreach ($lines as $l) {
                $grItems[] = $item = $gr->items()->create(collect($l)->except('net')->all());
                $inputs[] = new MovementInput($l['product_id'], $gr->warehouse_id, 'in', 'purchase', $l['base_qty'], $l['unit_cost'], date: $date, reference: $gr, referenceNumber: $gr->number,
                    reason: 'Penerimaan dari '.$supplier->name, fixedTotalCost: $l['total_cost'], serials: SerialTracker::take($serialPool, $l['product_id'], $l['base_qty']));
                $this->recordPurchasePrice($products[$l['product_id']], $l['unit_cost'], $supplier->id, $gr->number);
            }
            $this->ledger->post($inputs);
            app(\App\Domain\Inventory\ContainerSwap::class)->toSupplier($gr, $grItems, $products, $supplier->name, $date);

            if ($po) {
                $po->load('items');
                $complete = $po->items->every(fn ($i) => Dec::cmp($i->received_qty, $i->qty) >= 0);
                $po->forceFill(['status' => $complete ? 'received' : 'partial'])->saveQuietly();
            }

            $invoice = $this->createInvoice($gr, $supplier, $grItems, $data['supplier_invoice_number'] ?? null);
            app(AccountingPoster::class)->goodsReceipt($gr->fresh(['items', 'invoice', 'supplier']));
            AuditLogger::log('posted', $gr, "Penerimaan {$gr->number} diposting".($po ? " (PO {$po->number})" : ''), null, ['invoice' => $invoice->number, 'total' => $invoice->total, 'warnings' => $warnings]);

            return [$gr->fresh(['items', 'invoice']), $warnings];
        });
    }

    /** Pembatalan penerimaan: hanya bila fakturnya belum dibayar/diretur. */
    public function voidReceipt(GoodsReceipt $gr, string $reason): GoodsReceipt
    {
        return DB::transaction(function () use ($gr, $reason) {
            $gr = GoodsReceipt::whereKey($gr->id)->lockForUpdate()->with(['items', 'invoice'])->firstOrFail();
            if ($gr->status !== 'posted') {
                throw new InventoryException('Penerimaan ini sudah dibatalkan.');
            }
            $inv = $gr->invoice;
            if ($inv && (Dec::isPositive($inv->paid_amount) || Dec::isPositive($inv->returned_amount) || Dec::isPositive($inv->adjusted_amount))) {
                throw new InventoryException('Faktur sudah dibayar/diretur. Gunakan retur pembelian.');
            }
            foreach (StockMovement::where('reference_type', $gr->getMorphClass())->where('reference_id', $gr->id)->whereNull('reversal_of_id')->where('is_reversed', false)->get() as $m) {
                $this->ledger->reverse($m, "Batal {$gr->number}: {$reason}");
            }
            foreach ($gr->items as $item) {
                if ($item->purchase_order_item_id) {
                    $poItem = PurchaseOrderItem::lockForUpdate()->find($item->purchase_order_item_id);
                    $poItem?->update(['received_qty' => Dec::sub($poItem->received_qty, $item->qty)]);
                }
            }
            if ($gr->purchase_order_id) {
                $po = PurchaseOrder::with('items')->find($gr->purchase_order_id);
                $any = $po->items->contains(fn ($i) => Dec::isPositive($i->received_qty));
                $po->forceFill(['status' => $any ? 'partial' : 'approved'])->saveQuietly();
            }
            $inv?->forceFill(['status' => 'void', 'balance_due' => 0])->saveQuietly();
            app(JournalService::class)->reverseFor($gr, $reason);
            $gr->forceFill(['status' => 'void', 'voided_by' => Auth::id(), 'voided_at' => now(), 'void_reason' => $reason])->saveQuietly();
            AuditLogger::log('voided', $gr, "Penerimaan {$gr->number} dibatalkan", ['status' => 'posted'], ['status' => 'void'], $reason);

            return $gr;
        });
    }

    // ------------------------------- Hutang -------------------------------

    public function pay(PurchaseInvoice $invoice, array $data): SupplierPayment
    {
        return DB::transaction(function () use ($invoice, $data) {
            $inv = PurchaseInvoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $amount = Dec::round($data['amount'], 2);
            if ($inv->status !== 'posted' || ! Dec::isPositive($inv->balance_due)) {
                throw new InventoryException('Faktur ini tidak memiliki sisa hutang.');
            }
            if (Dec::cmp($amount, $inv->balance_due) > 0) {
                throw new InventoryException('Pembayaran melebihi sisa hutang Rp'.number_format((float) $inv->balance_due, 0, ',', '.').'.');
            }
            $payment = SupplierPayment::create(['number' => NumberSequence::next('supplier_payment'), 'purchase_invoice_id' => $inv->id, 'payment_batch_id' => $data['payment_batch_id'] ?? null, 'cash_account_id' => $data['cash_account_id'],
                'date' => $data['date'] ?? now()->toDateString(), 'amount' => $amount, 'reference' => $data['reference'] ?? null, 'notes' => $data['notes'] ?? null]);
            $this->cash->record((int) $data['cash_account_id'], 'out', 'purchase_payment', $amount, $payment, $payment->number, "Bayar faktur {$inv->number}", TxDate::parse($payment->date->toDateString()));
            $this->refreshInvoice($inv, paid: $amount);
            app(AccountingPoster::class)->supplierPayment($payment);

            return $payment;
        });
    }

    // ------------------------------- Retur pembelian -------------------------------

    /** @param array{reason:string, settlement:string, cash_account_id?:int, items: list<array{goods_receipt_item_id:int, qty:string}>} $data qty dalam satuan dasar */
    public function returnGoods(PurchaseInvoice $invoice, array $data): PurchaseReturn
    {
        return DB::transaction(function () use ($invoice, $data) {
            $inv = PurchaseInvoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if ($inv->status !== 'posted') {
                throw new InventoryException('Faktur ini sudah dibatalkan.');
            }
            $gr = GoodsReceipt::with('items.product')->findOrFail($inv->goods_receipt_id);
            $items = $gr->items->keyBy('id');
            $ret = PurchaseReturn::create(['number' => NumberSequence::next('purchase_return'), 'purchase_invoice_id' => $inv->id, 'supplier_id' => $inv->supplier_id,
                'warehouse_id' => $gr->warehouse_id, 'date' => now(), 'reason' => $data['reason'], 'settlement' => $data['settlement'], 'cash_account_id' => $data['cash_account_id'] ?? null]);

            $subtotal = '0';
            $tax = '0';
            $inputs = [];
            foreach ($data['items'] as $row) {
                $qty = Dec::round($row['qty'], 4);
                if (! Dec::isPositive($qty)) {
                    continue;
                }
                $item = $items[$row['goods_receipt_item_id']] ?? throw new InventoryException('Barang tidak ada di penerimaan ini.');
                if (Dec::cmp($qty, Dec::sub($item->base_qty, $item->returned_qty)) > 0) {
                    throw new InventoryException("Qty retur {$item->product->name} melebihi qty yang diterima.");
                }
                $amount = Dec::mul($qty, $item->unit_cost, 2);          // nilai di HPP asal (termasuk alokasi biaya)
                $lineTax = Dec::div(Dec::mul($amount, $item->tax_rate, 6), 100, 2);
                $ret->items()->create(['goods_receipt_item_id' => $item->id, 'product_id' => $item->product_id, 'qty' => $qty, 'unit_cost' => $item->unit_cost, 'amount' => $amount, 'tax_amount' => $lineTax]);
                $item->update(['returned_qty' => Dec::add($item->returned_qty, $qty)]);
                $inputs[] = new MovementInput($item->product_id, $gr->warehouse_id, 'out', 'supplier_return', $qty, null, reference: $ret, referenceNumber: $ret->number,
                    reason: "Retur ke supplier ({$inv->number}): {$data['reason']}", fixedTotalCost: $amount);
                $subtotal = Dec::add($subtotal, $amount, 2);
                $tax = Dec::add($tax, $lineTax, 2);
            }
            if ($inputs === []) {
                throw new InventoryException('Isi qty barang yang diretur.');
            }
            $this->ledger->post($inputs);
            $total = Dec::add($subtotal, $tax, 2);
            $ret->forceFill(['subtotal' => $subtotal, 'tax_amount' => $tax, 'total' => $total])->saveQuietly();

            if ($data['settlement'] === 'reduce_payable') {
                if (Dec::cmp($total, $inv->balance_due) > 0) {
                    throw new InventoryException('Nilai retur melebihi sisa hutang. Pilih pengembalian dana dari supplier.');
                }
            } else {
                $this->cash->record((int) ($data['cash_account_id'] ?? throw new InventoryException('Pilih akun kas penerima pengembalian dana.')), 'in', 'purchase_refund', $total, $ret, $ret->number, "Refund retur {$inv->number}");
            }
            $this->refreshInvoice($inv, returned: $total, reducePayable: $data['settlement'] === 'reduce_payable');
            app(AccountingPoster::class)->purchaseReturn($ret);
            AuditLogger::log('posted', $ret, "Retur pembelian {$ret->number}", null, ['total' => $total], $data['reason']);

            return $ret;
        });
    }

    // ------------------------------- helper -------------------------------

    private function createInvoice(GoodsReceipt $gr, Supplier $supplier, array $grItems, ?string $supplierInvoice): PurchaseInvoice
    {
        $subtotal = '0';
        $tax = '0';
        $inv = PurchaseInvoice::create([
            'number' => NumberSequence::next('purchase_invoice'), 'supplier_invoice_number' => $supplierInvoice, 'supplier_id' => $supplier->id, 'goods_receipt_id' => $gr->id,
            'date' => $gr->date->toDateString(),
            'due_date' => $supplier->term_type === 'credit' ? $gr->date->copy()->addDays($supplier->term_days)->toDateString() : $gr->date->toDateString(),
        ]);
        foreach ($grItems as $item) {
            $line = Dec::sub(Dec::mul($item->qty, $item->unit_price, 4), $item->discount, 2);
            $lineTax = Dec::div(Dec::mul(Dec::add($line, $item->extra_cost, 2), $item->tax_rate, 6), 100, 2);
            $inv->items()->create(['goods_receipt_item_id' => $item->id, 'product_id' => $item->product_id, 'qty' => $item->qty, 'unit_price' => $item->unit_price,
                'discount' => $item->discount, 'tax_amount' => $lineTax, 'subtotal' => $line]);
            $subtotal = Dec::add($subtotal, $line, 2);
            $tax = Dec::add($tax, $lineTax, 2);
        }
        $total = Dec::add(Dec::add($subtotal, $gr->extra_cost, 2), $tax, 2);
        $inv->forceFill(['subtotal' => $subtotal, 'extra_cost' => $gr->extra_cost, 'tax_amount' => $tax, 'total' => $total, 'balance_due' => $total, 'payment_status' => 'unpaid', 'status' => 'posted'])->saveQuietly();

        return $inv;
    }

    private function refreshInvoice(PurchaseInvoice $inv, string $paid = '0', string $returned = '0', bool $reducePayable = false): void
    {
        $inv->paid_amount = Dec::add($inv->paid_amount, $paid, 2);
        $inv->returned_amount = Dec::add($inv->returned_amount, $returned, 2);
        $inv->balance_due = Dec::sub(Dec::sub($inv->balance_due, $paid, 2), $reducePayable ? $returned : '0', 2);
        $inv->payment_status = Dec::isZero($inv->balance_due) || Dec::isNegative($inv->balance_due) ? 'paid' : (Dec::isPositive($inv->paid_amount) ? 'partial' : 'unpaid');
        $inv->saveQuietly();
    }

    private function recordPurchasePrice(Product $product, string $unitCost, int $supplierId, string $source): void
    {
        $old = (string) $product->last_purchase_price;
        if (Dec::cmp($old, $unitCost) !== 0) {
            DB::table('products')->where('id', $product->id)->update(['last_purchase_price' => $unitCost]);
            ProductPriceHistory::create(['product_id' => $product->id, 'type' => 'purchase', 'old_price' => $old, 'new_price' => $unitCost, 'source' => $source, 'changed_by' => Auth::id()]);
        }
        ProductSupplier::updateOrCreate(['product_id' => $product->id, 'supplier_id' => $supplierId], ['last_price' => $unitCost]);
    }

    private function conversion(Product $product, int $unitId): string
    {
        if ($unitId === (int) $product->base_unit_id) {
            return '1';
        }

        return (string) (ProductUnit::where(['product_id' => $product->id, 'unit_id' => $unitId])->value('conversion') ?? throw new InventoryException("Satuan tidak terdaftar untuk {$product->name}."));
    }
}
