<?php

namespace App\Domain\Sales;

use App\Domain\Accounting\AccountingPoster;
use App\Domain\Accounting\JournalService;
use App\Domain\Audit\AuditLogger;
use App\Domain\Finance\CashLedger;
use App\Domain\Inventory\InventoryException;
use App\Domain\Inventory\InventoryLedger;
use App\Domain\Inventory\MovementInput;
use App\Domain\Inventory\SerialTracker;
use App\Domain\Realtime\Realtime;
use App\Domain\Settings\NumberSequence;
use App\Domain\Support\CurrentBusiness;
use App\Domain\Support\Dec;
use App\Domain\Support\Tagging;
use App\Domain\Support\TxDate;
use App\Models\AdjustmentNote;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\DownPaymentApplication;
use App\Models\Giro;
use App\Models\PaymentMethod;
use App\Models\PosSession;
use App\Models\PriceLevel;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\StockMovement;
use App\Models\Warehouse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Penjualan (POS & invoice). Semua angka dihitung ulang di server.
 *
 *   Penjualan kotor = Σ qty × harga
 *   − diskon baris − promo − diskon transaksi  = penjualan bersih (+ PPN jika harga belum termasuk pajak)
 *   PPN keluaran dicatat terpisah (kewajiban), bukan pendapatan.
 *   HPP dari InventoryLedger saat stok dikurangi; laba kotor = penjualan bersih − HPP.
 */
class SaleService
{
    public function __construct(
        private InventoryLedger $ledger,
        private CashLedger $cash,
        private PricingService $pricing,
        private ReceiptService $receipts,
    ) {}

    /** Hitung tanpa menyimpan (dipakai POS untuk pratinjau total & promo). */
    public function quote(array $data): array
    {
        return $this->calculate($this->withPoints($data));
    }

    /** Poin member yang dipakai diubah jadi nilai rupiah (diskon transaksi). */
    private function withPoints(array $data): array
    {
        $points = (int) ($data['points_redeem'] ?? 0);
        if ($points > 0) {
            $data['_points_value'] = app(LoyaltyService::class)->valueFor(! empty($data['customer_id']) ? Customer::find($data['customer_id']) : null, $points);
        }

        return $data;
    }

    public function create(array $data): Sale
    {
        return DB::transaction(function () use ($data) {
            $data = $this->withPoints($data);
            $calc = $this->calculate($data);
            $business = CurrentBusiness::get();
            $customer = ! empty($data['customer_id']) ? Customer::find($data['customer_id']) : null;
            $session = ! empty($data['pos_session_id']) ? PosSession::whereKey($data['pos_session_id'])->lockForUpdate()->first() : null;
            $offline = ! empty($data['_offline']); // transaksi kasir offline yang disinkronkan (sesi boleh sudah ditutup)
            if ($data['source'] === 'pos' && (! $session || $session->user_id !== Auth::id() || ($session->status !== 'open' && ! $offline))) {
                throw new InventoryException('Sesi kasir belum dibuka atau sudah ditutup. Buka kasir terlebih dahulu.');
            }

            // ---- pembayaran ----
            $methods = PaymentMethod::whereIn('id', collect($data['payments'] ?? [])->pluck('payment_method_id'))->get()->keyBy('id');
            $nonCredit = '0';
            $cashTendered = '0';
            foreach ($data['payments'] ?? [] as $p) {
                $m = $methods[$p['payment_method_id']] ?? throw new InventoryException('Metode pembayaran tidak valid.');
                if ($m->type === 'credit') {
                    continue;
                }
                if ($m->requires_reference && empty($p['reference']) && $business->setting('pos_require_reference_non_cash', true)) {
                    throw new InventoryException("No. referensi wajib diisi untuk pembayaran {$m->name}.");
                }
                $nonCredit = Dec::add($nonCredit, $p['amount'], 2);
                if ($m->type === 'cash') {
                    $cashTendered = Dec::add($cashTendered, $p['amount'], 2);
                }
            }
            $total = $calc['total'];
            $change = '0';
            if (Dec::cmp($nonCredit, $total) > 0) {
                $change = Dec::sub($nonCredit, $total, 2);
                if (Dec::cmp($change, $cashTendered) > 0) {
                    throw new InventoryException('Pembayaran non-tunai melebihi total tagihan. Kembalian hanya bisa dari pembayaran tunai.');
                }
            }
            $paid = Dec::sub($nonCredit, $change, 2);
            $balance = Dec::sub($total, $paid, 2);
            if (Dec::isPositive($balance)) {
                if (! $customer) {
                    throw new InventoryException('Pembayaran belum lunas. Pilih pelanggan agar sisa tagihan tercatat sebagai piutang.');
                }
                if (Dec::isPositive($customer->credit_limit)) {
                    $outstanding = (string) Sale::where('customer_id', $customer->id)->where('status', 'posted')->sum('balance_due');
                    if (Dec::cmp(Dec::add($outstanding, $balance, 2), $customer->credit_limit) > 0) {
                        throw new InventoryException("Melebihi limit piutang {$customer->name} (limit Rp".number_format((float) $customer->credit_limit, 0, ',', '.').', sisa piutang Rp'.number_format((float) $outstanding, 0, ',', '.').').');
                    }
                }
            }

            $warehouse = Warehouse::findOrFail($data['warehouse_id']);
            $date = ! empty($data['date']) ? TxDate::parse($data['date']) : now();
            $sale = Sale::create([
                'number' => NumberSequence::next('sale'),
                'source' => $data['source'],
                'date' => $date,
                'due_date' => Dec::isPositive($balance) ? ($data['due_date'] ?? $date->copy()->addDays(max(0, (int) ($customer?->term_days ?: $business->setting('customer_default_term_days', 14))))->toDateString()) : null,
                'customer_id' => $customer?->id,
                'warehouse_id' => $warehouse->id,
                'branch_id' => $warehouse->branch_id,
                'pos_session_id' => $session?->id,
                'delivery_id' => $data['_delivery_id'] ?? null,
                'sales_order_id' => $data['_sales_order_id'] ?? null,
                'salesman_id' => $data['salesman_id'] ?? $customer?->salesman_id,
                'channel_id' => $data['channel_id'] ?? null,
                'price_level_id' => $calc['price_level_id'],
                'gross_amount' => $calc['gross_amount'],
                'line_discount' => $calc['line_discount'],
                'discount_amount' => $calc['discount_amount'],
                'net_amount' => $calc['net_amount'],
                'tax_amount' => $calc['tax_amount'],
                'rounding' => $calc['rounding'],
                'total' => $total,
                'paid_amount' => $paid,
                'change_amount' => $change,
                'balance_due' => $balance,
                'price_includes_tax' => $calc['price_includes_tax'],
                'payment_status' => Dec::isZero($balance) ? 'paid' : (Dec::isPositive($paid) ? 'partial' : 'unpaid'),
                'status' => 'posted',
                'notes' => $data['notes'] ?? null,
                'offline_id' => $offline ? $data['_offline_id'] : null,
                'offline_at' => $offline ? $date : null,
            ] + Tagging::extract($data));

            // ---- barang & stok ----
            $inputs = [];
            $lineIndex = [];
            $serialPool = SerialTracker::pool($data['items'] ?? []);
            foreach ($calc['lines'] as $i => $line) {
                $item = $sale->items()->create(collect($line)->only(['product_id', 'container_for_id', 'unit_id', 'qty', 'conversion', 'base_qty', 'unit_price', 'discount', 'promo_discount', 'promotion_id', 'subtotal', 'tax_rate', 'tax_amount', 'net_amount'])->all());
                $calc['lines'][$i]['item'] = $item;
                // harga wadah: wadahnya ikut keluar bersama isinya, stok wadah kosong tidak berubah
                if (! empty($data['_delivery_id']) || ! empty($line['container_for_id'])) {
                    continue; // barang sudah keluar saat pengiriman; HPP diambil dari DO
                }
                $product = $calc['products'][$line['product_id']];
                foreach ($this->stockComponents($product, $line['base_qty']) as [$pid, $qty]) {
                    $inputs[] = new MovementInput($pid, $warehouse->id, 'out', 'sale', $qty, null, date: $date, reference: $sale, referenceNumber: $sale->number, reason: 'Penjualan'.($customer ? ' ke '.$customer->name : ''),
                        serials: SerialTracker::take($serialPool, $pid, $qty));
                    $lineIndex[] = $item;
                }
                $calc['lines'][$i]['item'] = $item;
            }
            $movements = $this->ledger->post($inputs);
            if (empty($data['_delivery_id'])) {
                app(\App\Domain\Inventory\ContainerSwap::class)->fromCustomer($sale, $calc['lines'], $warehouse->id, $date);
            }
            $cogs = [];
            foreach ($movements as $k => $m) {
                $id = $lineIndex[$k]->id;
                $cogs[$id] = Dec::add($cogs[$id] ?? '0', $m->total_cost, 2);
            }
            foreach ($calc['lines'] as $line) {
                $line['item']->update(['cogs' => $line['cogs_fixed'] ?? ($cogs[$line['item']->id] ?? '0')]);
                $cogs[$line['item']->id] = $line['cogs_fixed'] ?? ($cogs[$line['item']->id] ?? '0');
            }
            $totalCogs = Dec::sum($cogs);

            // ---- kas ----
            $changeLeft = $change;
            foreach ($data['payments'] ?? [] as $p) {
                $m = $methods[$p['payment_method_id']];
                if ($m->type === 'credit' || ! Dec::isPositive($p['amount'])) {
                    continue;
                }
                $amount = Dec::round($p['amount'], 2);
                if ($m->type === 'cash' && Dec::isPositive($changeLeft)) {
                    $deduct = Dec::min($changeLeft, $amount);
                    $amount = Dec::sub($amount, $deduct, 2);
                    $changeLeft = Dec::sub($changeLeft, $deduct, 2);
                }
                if (! Dec::isPositive($amount)) {
                    continue;
                }
                $accountId = $m->type === 'cash' && $session ? $session->cash_account_id : ($m->cash_account_id ?? $session?->cash_account_id ?? throw new InventoryException("Metode {$m->name} belum dihubungkan ke akun kas/bank. Atur di Data Master → Metode Pembayaran."));
                SalePayment::create(['sale_id' => $sale->id, 'payment_method_id' => $m->id, 'cash_account_id' => $accountId, 'date' => $date, 'amount' => $amount, 'reference' => $p['reference'] ?? null, 'kind' => 'sale', 'created_by' => Auth::id()]);
                $this->cash->record($accountId, 'in', 'sale', $amount, $sale, $sale->number, 'Penjualan '.$m->name, $date);
            }

            $sale->forceFill(['cogs_amount' => $totalCogs, 'gross_profit' => Dec::sub($calc['net_amount'], $totalCogs, 2)])->saveQuietly();
            $this->receipts->createFor($sale, $data['shipping'] ?? []);
            app(LoyaltyService::class)->applySale($sale, (int) ($data['points_redeem'] ?? 0), (string) ($data['_points_value'] ?? '0'));
            app(AccountingPoster::class)->sale($sale->fresh(['items', 'payments', 'customer']));
            AuditLogger::log('posted', $sale, "Penjualan {$sale->number} diposting", null, ['total' => $total, 'paid' => $paid, 'balance' => $balance, 'cogs' => $totalCogs]);
            Realtime::emit('sale.created', $sale, ['number' => $sale->number, 'total' => (string) $total, 'source' => $sale->source, 'session_id' => $sale->pos_session_id,
                'customer' => $sale->customer?->name, 'items' => count($calc['lines'])]);

            return $sale->fresh(['items', 'payments', 'receipt']);
        });
    }

    public function payReceivable(Sale $sale, array $data): Sale
    {
        return DB::transaction(function () use ($sale, $data) {
            $sale = Sale::whereKey($sale->id)->lockForUpdate()->firstOrFail();
            if ($sale->status !== 'posted' || ! Dec::isPositive($sale->balance_due)) {
                throw new InventoryException('Penjualan ini tidak memiliki sisa tagihan.');
            }
            $amount = Dec::round($data['amount'], 2);
            if (Dec::cmp($amount, $sale->balance_due) > 0) {
                throw new InventoryException('Pembayaran melebihi sisa tagihan Rp'.number_format((float) $sale->balance_due, 0, ',', '.').'.');
            }
            $method = PaymentMethod::findOrFail($data['payment_method_id']);
            if ($method->type === 'credit') {
                throw new InventoryException('Pilih metode pembayaran tunai/non-tunai.');
            }
            $accountId = $data['cash_account_id'] ?? $method->cash_account_id ?? throw new InventoryException('Pilih akun kas/bank penerima.');
            $date = ! empty($data['date']) ? TxDate::parse($data['date']) : now();

            $payment = SalePayment::create(['sale_id' => $sale->id, 'payment_batch_id' => $data['payment_batch_id'] ?? null, 'payment_method_id' => $method->id, 'cash_account_id' => $accountId, 'date' => $date, 'amount' => $amount, 'reference' => $data['reference'] ?? null, 'kind' => 'receivable', 'created_by' => Auth::id()]);
            app(AccountingPoster::class)->receivablePayment($sale, $payment);
            $this->cash->record((int) $accountId, 'in', 'receivable_payment', $amount, $sale, $sale->number, 'Pelunasan piutang', $date);

            $paid = Dec::add($sale->paid_amount, $amount, 2);
            $balance = Dec::sub($sale->balance_due, $amount, 2);
            $sale->forceFill(['paid_amount' => $paid, 'balance_due' => $balance, 'payment_status' => Dec::isZero($balance) ? 'paid' : 'partial'])->saveQuietly();
            if (Dec::isZero($balance)) {
                $this->receipts->autoAdvance($sale, 'paid', 'Lunas');
            }
            Realtime::emit('sale.paid', $sale, ['number' => $sale->number, 'amount' => (string) $amount, 'session_id' => $sale->pos_session_id]);
            AuditLogger::log('payment', $sale, "Pembayaran piutang {$sale->number}", ['balance_due' => Dec::add($balance, $amount, 2)], ['balance_due' => $balance, 'amount' => $amount]);

            return $sale;
        });
    }

    public function void(Sale $sale, string $reason): Sale
    {
        return DB::transaction(function () use ($sale, $reason) {
            $sale = Sale::whereKey($sale->id)->lockForUpdate()->firstOrFail();
            if ($sale->status !== 'posted') {
                throw new InventoryException('Penjualan ini sudah dibatalkan.');
            }
            if ($sale->returns()->exists()) {
                throw new InventoryException('Penjualan yang sudah memiliki retur tidak dapat dibatalkan.');
            }
            if (DownPaymentApplication::where('applicable_type', $sale->getMorphClass())->where('applicable_id', $sale->id)->exists()) {
                throw new InventoryException('Faktur ini sudah dilunasi dengan uang muka. Gunakan retur penjualan.');
            }
            if (Giro::where('invoice_type', $sale->getMorphClass())->where('invoice_id', $sale->id)->whereIn('status', ['pending', 'cleared'])->exists()) {
                throw new InventoryException('Faktur ini sudah dibayar dengan cek/giro. Batalkan/tolak giro dulu atau gunakan retur penjualan.');
            }
            if (AdjustmentNote::where('invoice_type', $sale->getMorphClass())->where('invoice_id', $sale->id)->where('status', 'posted')->exists()) {
                throw new InventoryException('Faktur ini memiliki nota potong. Batalkan nota potongnya dulu.');
            }
            if ($sale->pos_session_id && PosSession::whereKey($sale->pos_session_id)->value('status') === 'closed') {
                throw new InventoryException('Sesi kasir untuk transaksi ini sudah ditutup. Gunakan retur penjualan.');
            }

            $movements = StockMovement::where('reference_type', $sale->getMorphClass())->where('reference_id', $sale->id)->whereNull('reversal_of_id')->where('is_reversed', false)->orderBy('id')->get();
            foreach ($movements as $m) {
                $this->ledger->reverse($m, "Batal {$sale->number}: {$reason}");
            }
            $this->cash->reverseFor($sale, "Batal {$sale->number}: {$reason}");
            app(JournalService::class)->reverseFor($sale, $reason);
            $sale->payments()->update(['is_void' => true]);
            $sale->forceFill(['status' => 'void', 'voided_by' => Auth::id(), 'voided_at' => now(), 'void_reason' => $reason])->saveQuietly();
            if ($sale->delivery_id) {
                // pengiriman kembali "belum ditagih" sehingga bisa difakturkan ulang
                Delivery::whereKey($sale->delivery_id)->update(['status' => 'posted', 'sale_id' => null]);
            }
            $this->receipts->autoAdvance($sale, 'cancelled', $reason, force: true);
            app(LoyaltyService::class)->reverseSale($sale);
            AuditLogger::log('voided', $sale, "Penjualan {$sale->number} dibatalkan", ['status' => 'posted'], ['status' => 'void'], $reason);
            Realtime::emit('sale.voided', $sale, ['number' => $sale->number, 'total' => (string) $sale->total, 'session_id' => $sale->pos_session_id]);

            return $sale;
        });
    }

    // -------------------------------------------------------------------------------------

    private function calculate(array $data): array
    {
        $business = CurrentBusiness::get();
        $user = Auth::user();
        $customer = ! empty($data['customer_id']) ? Customer::find($data['customer_id']) : null;
        $priceLevelId = $customer?->price_level_id ?? PriceLevel::where('is_default', true)->value('id');
        // PPN mengikuti tarif pajak jual tiap produk; "harga termasuk pajak" mengikuti pengaturan bisnis
        $includesTax = (bool) $business->setting('price_includes_tax', false);
        $taxable = true;
        $canPrice = $user?->can('product.update_price') || $user?->can('sale.discount');
        $branchId = Warehouse::find($data['warehouse_id'] ?? null)?->branch_id;
        $promos = $this->pricing->activePromotions();
        // harga sudah disepakati (SO) atau sudah dibayar di kasir offline: pakai harga baris apa adanya, tanpa promo otomatis
        $fromOrder = ! empty($data['_from_order']) || ! empty($data['_offline']); // diisi internal, bukan dari request

        $items = $data['items'] ?? [];
        if ($items === []) {
            throw new InventoryException('Keranjang masih kosong.');
        }
        $products = Product::with(['units', 'container.units'])->whereIn('id', array_column($items, 'product_id'))->get()->keyBy('id');

        $lines = [];
        foreach ($items as $row) {
            $product = $products[$row['product_id']] ?? throw new InventoryException('Produk tidak ditemukan.');
            if (! $product->is_sellable || ! $product->is_active || $product->has_variants) {
                throw new InventoryException("{$product->name} tidak dapat dijual.");
            }
            $unitId = (int) ($row['unit_id'] ?? $product->base_unit_id);
            $qty = Dec::round($row['qty'], 4);
            if (! Dec::isPositive($qty)) {
                throw new InventoryException("Qty {$product->name} harus lebih dari 0.");
            }
            $conversion = $this->pricing->conversion($product, $unitId);
            $listPrice = $this->pricing->unitPrice($product, $unitId, $priceLevelId, $qty);
            $price = isset($row['unit_price']) && $row['unit_price'] !== '' && ($canPrice || $fromOrder) ? Dec::round($row['unit_price'], 2) : $listPrice;
            if (! Dec::isPositive($price) && ! $business->setting('sale_allow_zero_price', false)) {
                throw new InventoryException("Harga jual {$product->name} masih Rp0. Atur harga di data produk.");
            }
            $gross = Dec::mul($qty, $price, 2);
            $discount = $canPrice || $fromOrder || ($user?->can('sale.discount')) ? Dec::round($row['discount'] ?? 0, 2) : '0';
            $baseQty = Dec::mul($qty, $conversion, 4);
            // harga dari Sales Order sudah disepakati: promo otomatis tidak diterapkan lagi
            [$promoDiscount, $promo] = $fromOrder ? ['0', null] : $this->pricing->promoFor($product, $baseQty, Dec::div($price, $conversion, 4), $branchId, $promos);
            $subtotal = Dec::sub(Dec::sub($gross, $discount, 2), $promoDiscount, 2);
            if (Dec::isNegative($subtotal)) {
                throw new InventoryException("Diskon {$product->name} melebihi harga.");
            }
            $lines[] = [
                'product_id' => $product->id, 'name' => $product->name, 'sku' => $product->sku, 'unit_id' => $unitId, 'qty' => $qty, 'conversion' => $conversion, 'base_qty' => $baseQty,
                'unit_price' => $price, 'list_price' => $listPrice, 'gross' => $gross, 'discount' => $discount, 'promo_discount' => $promoDiscount, 'promotion_id' => $promo?->id, 'promotion_name' => $promo?->name,
                'subtotal' => $subtotal, 'tax_rate' => $fromOrder && isset($row['tax_rate']) ? Dec::round($row['tax_rate'], 2) : ($taxable ? (string) $product->sales_tax_rate : '0'),
                'cogs_fixed' => $row['cogs'] ?? null,
            ];
            // barang tukar wadah (gas, galon): pembeli menyerahkan wadah kosong, atau membeli wadahnya sekalian
            $container = $product->container;
            if ($container && $container->track_stock) {
                $swap = empty($row['no_swap']);
                $lines[array_key_last($lines)] += ['container_name' => $container->name, 'container_id' => $container->id, 'swap' => $swap];
                if (! $swap) {
                    $cPrice = $this->pricing->unitPrice($container, $container->base_unit_id, $priceLevelId, $baseQty);
                    if (! Dec::isPositive($cPrice)) {
                        throw new InventoryException("Harga jual {$container->name} masih Rp0. Atur harga wadah di data produk.");
                    }
                    $cGross = Dec::mul($baseQty, $cPrice, 2);
                    $lines[] = [
                        'product_id' => $container->id, 'name' => $container->name.' (beli wadah)', 'sku' => $container->sku, 'unit_id' => $container->base_unit_id, 'qty' => $baseQty, 'conversion' => '1', 'base_qty' => $baseQty,
                        'unit_price' => $cPrice, 'list_price' => $cPrice, 'gross' => $cGross, 'discount' => '0', 'promo_discount' => '0', 'promotion_id' => null, 'promotion_name' => null,
                        'subtotal' => $cGross, 'tax_rate' => $taxable ? (string) $container->sales_tax_rate : '0', 'cogs_fixed' => '0', 'container_for_id' => $product->id,
                    ];
                }
            }
        }

        $subtotalSum = Dec::sum(array_column($lines, 'subtotal'));
        $discountAmount = '0';
        if (! empty($data['discount_percent'])) {
            $discountAmount = Dec::div(Dec::mul($subtotalSum, $data['discount_percent'], 4), 100, 2);
        } elseif (! empty($data['discount_amount'])) {
            $discountAmount = Dec::round($data['discount_amount'], 2);
        }
        if (Dec::isPositive($discountAmount) && ! $fromOrder && ! $user?->can('sale.discount')) {
            throw new InventoryException('Anda tidak berwenang memberi diskon transaksi.');
        }
        // potongan dari poin member (tidak butuh izin diskon)
        if (Dec::isPositive((string) ($data['_points_value'] ?? '0'))) {
            $discountAmount = Dec::add($discountAmount, $data['_points_value'], 2);
            if (Dec::cmp($discountAmount, $subtotalSum) > 0) {
                throw new InventoryException('Nilai poin yang dipakai melebihi total belanja. Kurangi jumlah poin.');
            }
        }
        if (Dec::cmp($discountAmount, $subtotalSum) > 0) {
            throw new InventoryException('Diskon transaksi melebihi total belanja.');
        }

        // alokasikan diskon transaksi proporsional, lalu hitung DPP & PPN per baris
        $allocated = '0';
        $net = '0';
        $tax = '0';
        foreach ($lines as $i => &$line) {
            $share = $i === array_key_last($lines) ? Dec::sub($discountAmount, $allocated, 2)
                : (Dec::isZero($subtotalSum) ? '0' : Dec::div(Dec::mul($discountAmount, $line['subtotal'], 6), $subtotalSum, 2));
            $allocated = Dec::add($allocated, $share, 2);
            $after = Dec::sub($line['subtotal'], $share, 2);
            $rate = $line['tax_rate'];
            if ($includesTax && Dec::isPositive($rate)) {
                $dpp = Dec::div(Dec::mul($after, 100, 6), Dec::add(100, $rate, 6), 2);
                $lineTax = Dec::sub($after, $dpp, 2);
            } else {
                $dpp = $after;
                $lineTax = Dec::div(Dec::mul($after, $rate, 6), 100, 2);
            }
            $line['net_amount'] = $dpp;
            $line['tax_amount'] = $lineTax;
            $net = Dec::add($net, $dpp, 2);
            $tax = Dec::add($tax, $lineTax, 2);
        }
        unset($line);

        $raw = Dec::add($net, $tax, 2);
        $rounding = '0';
        if ($business->setting('rounding_enabled', false)) {
            $unit = (int) $business->setting('rounding_unit', 100) ?: 100;
            $rounded = Dec::mul(Dec::round(Dec::div($raw, $unit, 6), 0), $unit, 2);
            $rounding = Dec::sub($rounded, $raw, 2);
        }

        return [
            'lines' => $lines,
            'products' => $products->all(),
            'price_level_id' => $priceLevelId,
            'price_includes_tax' => $includesTax,
            'gross_amount' => Dec::sum(array_column($lines, 'gross')),
            'line_discount' => Dec::add(Dec::sum(array_column($lines, 'discount')), Dec::sum(array_column($lines, 'promo_discount')), 2),
            'discount_amount' => $discountAmount,
            'net_amount' => $net,
            'tax_amount' => $tax,
            'rounding' => $rounding,
            'total' => Dec::add($raw, $rounding, 2),
        ];
    }

    /** @return list<array{0:int,1:string}> produk yang benar-benar dikurangi stoknya */
    public function stockComponents(Product $product, string $baseQty): array
    {
        if ($product->type === 'service' || ! $product->track_stock && $product->type !== 'bundle') {
            return [];
        }
        if ($product->type === 'bundle') {
            return $product->bundleItems()->with('component:id,track_stock,type')->get()
                ->filter(fn ($b) => $b->component && $b->component->track_stock)
                ->map(fn ($b) => [$b->component_id, Dec::mul($baseQty, $b->qty, 4)])->values()->all();
        }

        return [[$product->id, $baseQty]];
    }
}
