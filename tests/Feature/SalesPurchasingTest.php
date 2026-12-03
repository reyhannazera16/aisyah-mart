<?php

namespace Tests\Feature;

use App\Domain\Inventory\InventoryException;
use App\Domain\Purchasing\PurchasingService;
use App\Domain\Sales\PosSessionService;
use App\Domain\Sales\SaleService;
use App\Domain\Sales\SalesReturnService;
use App\Models\BusinessSetting;
use App\Models\CashAccount;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SalesPurchasingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Warehouse $wh;

    private CashAccount $drawer;

    private CashAccount $bank;

    private PaymentMethod $cash;

    private PaymentMethod $qris;

    private PaymentMethod $credit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->userWithRole('admin');
        $this->actingAs($this->user);
        $this->wh = Warehouse::create(['code' => 'GU', 'name' => 'Gudang']);
        $this->drawer = CashAccount::create(['code' => 'LACI', 'name' => 'Laci', 'type' => 'cash']);
        $this->bank = CashAccount::create(['code' => 'BANK', 'name' => 'Bank', 'type' => 'bank']);
        $this->cash = PaymentMethod::create(['code' => 'CASH', 'name' => 'Tunai', 'type' => 'cash', 'cash_account_id' => $this->drawer->id]);
        $this->qris = PaymentMethod::create(['code' => 'QRIS', 'name' => 'QRIS', 'type' => 'qris', 'requires_reference' => false, 'cash_account_id' => $this->bank->id]);
        $this->credit = PaymentMethod::create(['code' => 'KREDIT', 'name' => 'Tempo', 'type' => 'credit']);
    }

    private function product(string $sku, string $price, string $tax = '0'): Product
    {
        $p = Product::create(['sku' => $sku, 'name' => "Produk {$sku}", 'base_unit_id' => $this->unit()->id, 'selling_price' => $price, 'sales_tax_rate' => $tax]);
        $p->units()->create(['unit_id' => $p->base_unit_id, 'conversion' => 1, 'is_base' => true]);

        return $p;
    }

    private function stock(Product $p, string $qty, string $cost): void
    {
        $supplier = Supplier::firstOrCreate(['code' => 'S1'], ['name' => 'Supplier']);
        app(PurchasingService::class)->receive(['supplier_id' => $supplier->id, 'warehouse_id' => $this->wh->id, 'date' => now()->toDateString(),
            'items' => [['product_id' => $p->id, 'qty' => $qty, 'unit_price' => $cost]]]);
    }

    private function openSession()
    {
        return app(PosSessionService::class)->open($this->wh->id, $this->drawer->id, '100000');
    }

    public function test_master_prompt_profit_example(): void
    {
        // 10 × Rp50.000, HPP Rp30.000, diskon transaksi Rp10.000 → penjualan bersih 490.000, laba kotor 190.000
        $a = $this->product('A', '50000');
        $this->stock($a, '10', '30000');
        $s = $this->openSession();

        $sale = app(SaleService::class)->create(['source' => 'pos', 'warehouse_id' => $this->wh->id, 'pos_session_id' => $s->id, 'discount_amount' => 10000,
            'items' => [['product_id' => $a->id, 'qty' => 10]], 'payments' => [['payment_method_id' => $this->cash->id, 'amount' => 500000]]]);

        $this->assertSame('500000.00', $sale->gross_amount);
        $this->assertSame('490000.00', $sale->net_amount);
        $this->assertSame('300000.00', $sale->cogs_amount);
        $this->assertSame('190000.00', $sale->gross_profit);
        $this->assertSame('10000.00', $sale->change_amount);
        $this->assertSame('490000.00', $this->drawer->fresh()->balance, 'Kas bertambah sebesar yang benar-benar diterima (tanpa kembalian)');
        $this->assertSame('0.0000', $a->fresh()->stock_qty);
        $this->assertSame('completed', $sale->receipt->status);
    }

    public function test_mixed_payment_tax_and_promo(): void
    {
        $a = $this->product('A', '10000', '11');
        $this->stock($a, '10', '6000');
        Promotion::create(['code' => 'B2G1', 'name' => 'Beli 2 gratis 1', 'type' => 'buy_x_get_y', 'buy_qty' => 2, 'free_qty' => 1, 'scope' => 'products', 'product_ids' => [$a->id]]);
        $s = $this->openSession();

        $sale = app(SaleService::class)->create(['source' => 'pos', 'warehouse_id' => $this->wh->id, 'pos_session_id' => $s->id,
            'items' => [['product_id' => $a->id, 'qty' => 3]],
            'payments' => [['payment_method_id' => $this->qris->id, 'amount' => 15000], ['payment_method_id' => $this->cash->id, 'amount' => 10000]]]);

        // 3 × 10.000 = 30.000, gratis 1 → 20.000, PPN 11% = 2.200 → 22.200
        $this->assertSame('10000.00', $sale->items->first()->promo_discount);
        $this->assertSame('20000.00', $sale->net_amount);
        $this->assertSame('2200.00', $sale->tax_amount);
        $this->assertSame('22200.00', $sale->total);
        $this->assertSame('2800.00', $sale->change_amount);
        $this->assertSame('15000.00', $this->bank->fresh()->balance);
        $this->assertSame('7200.00', $this->drawer->fresh()->balance);
        $this->assertSame('18000.00', $sale->cogs_amount);
    }

    public function test_credit_sale_requires_customer_respects_limit_and_can_be_paid(): void
    {
        $a = $this->product('A', '100000');
        $this->stock($a, '10', '50000');
        $svc = app(SaleService::class);
        $base = ['source' => 'invoice', 'warehouse_id' => $this->wh->id, 'items' => [['product_id' => $a->id, 'qty' => 2]], 'payments' => [['payment_method_id' => $this->credit->id, 'amount' => 200000]]];

        try {
            $svc->create($base);
            $this->fail('Harus wajib pelanggan');
        } catch (InventoryException $e) {
            $this->assertStringContainsString('Pilih pelanggan', $e->getMessage());
        }

        $c = Customer::create(['code' => 'C1', 'name' => 'Toko Budi', 'term_type' => 'credit', 'term_days' => 30, 'credit_limit' => 250000]);
        $sale = $svc->create($base + ['customer_id' => $c->id]);
        $this->assertSame('200000.00', $sale->balance_due);
        $this->assertSame('unpaid', $sale->payment_status);
        $this->assertSame(now()->addDays(30)->toDateString(), $sale->due_date->toDateString());
        $this->assertSame('0.00', $this->drawer->fresh()->balance, 'Penjualan kredit tidak menambah kas');
        $this->assertSame('waiting_payment', $sale->receipt->status);

        $this->expectExceptionMessage('limit piutang');
        try {
            $svc->create($base + ['customer_id' => $c->id]);
        } finally {
            $paid = $svc->payReceivable($sale, ['amount' => 200000, 'payment_method_id' => $this->qris->id]);
            $this->assertSame('paid', $paid->payment_status);
            $this->assertSame('200000.00', $this->bank->fresh()->balance);
            $this->assertSame('paid', $sale->receipt->fresh()->status);
        }
    }

    public function test_void_restores_stock_and_cash(): void
    {
        $a = $this->product('A', '5000');
        $this->stock($a, '10', '3000');
        $s = $this->openSession();
        $sale = app(SaleService::class)->create(['source' => 'pos', 'warehouse_id' => $this->wh->id, 'pos_session_id' => $s->id,
            'items' => [['product_id' => $a->id, 'qty' => 4]], 'payments' => [['payment_method_id' => $this->cash->id, 'amount' => 20000]]]);

        app(SaleService::class)->void($sale, 'Salah scan');
        $this->assertSame('10.0000', $a->fresh()->stock_qty);
        $this->assertSame('0.00', $this->drawer->fresh()->balance);
        $this->assertSame('cancelled', $sale->receipt->fresh()->status);
        $this->assertSame('void', $sale->fresh()->status);
    }

    public function test_sales_return_restocks_at_original_cost_and_refunds(): void
    {
        $a = $this->product('A', '10000');
        $this->stock($a, '10', '4000');
        $s = $this->openSession();
        $sale = app(SaleService::class)->create(['source' => 'pos', 'warehouse_id' => $this->wh->id, 'pos_session_id' => $s->id,
            'items' => [['product_id' => $a->id, 'qty' => 5]], 'payments' => [['payment_method_id' => $this->cash->id, 'amount' => 50000]]]);
        $this->stock($a, '5', '8000'); // HPP rata-rata naik jadi 6000

        $ret = app(SalesReturnService::class)->create($sale, ['reason' => 'Kemasan rusak', 'settlement' => 'refund', 'cash_account_id' => $this->drawer->id,
            'items' => [['sale_item_id' => $sale->items->first()->id, 'qty' => 2, 'condition' => 'good']]]);

        $this->assertSame('20000.00', $ret->total);
        $this->assertSame('8000.00', $ret->cogs_amount, 'HPP retur memakai HPP transaksi asal (4000)');
        $p = $a->fresh();
        $this->assertSame('12.0000', $p->stock_qty);
        $this->assertSame('68000.00', $p->stock_value); // 5×4000 + 5×8000 + 2×4000 (retur di HPP asal)
        $this->assertSame('30000.00', $this->drawer->fresh()->balance);

        $this->expectException(InventoryException::class);
        app(SalesReturnService::class)->create($sale, ['reason' => 'x', 'settlement' => 'refund', 'cash_account_id' => $this->drawer->id,
            'items' => [['sale_item_id' => $sale->items->first()->id, 'qty' => 4, 'condition' => 'good']]]);
    }

    public function test_purchase_order_partial_receipt_invoice_payment_and_return(): void
    {
        $a = $this->product('A', '10000');
        $supplier = Supplier::create(['code' => 'S1', 'name' => 'PT Sumber', 'term_type' => 'credit', 'term_days' => 14]);
        $svc = app(PurchasingService::class);
        $po = $svc->savePo(['supplier_id' => $supplier->id, 'warehouse_id' => $this->wh->id, 'date' => now()->toDateString(), 'submit' => true,
            'items' => [['product_id' => $a->id, 'qty' => 10, 'unit_price' => 5000, 'tax_rate' => 11]]]);
        $this->assertSame('approved', $po->status);
        $this->assertSame('55500.00', $po->total);
        $poItem = $po->items->first();

        [$gr] = $svc->receive(['purchase_order_id' => $po->id, 'date' => now()->toDateString(), 'items' => [['purchase_order_item_id' => $poItem->id, 'product_id' => $a->id, 'qty' => 4]]]);
        $this->assertSame('partial', $po->fresh()->status);
        $this->assertSame('5000.0000', $a->fresh()->current_cost, 'PPN masukan tidak masuk HPP');
        $inv = $gr->invoice;
        $this->assertSame('22200.00', $inv->total);
        $this->assertSame(now()->addDays(14)->toDateString(), $inv->due_date->toDateString());

        try {
            $svc->receive(['purchase_order_id' => $po->id, 'date' => now()->toDateString(), 'items' => [['purchase_order_item_id' => $poItem->id, 'product_id' => $a->id, 'qty' => 7]]]);
            $this->fail('Harus memperingatkan kelebihan PO');
        } catch (InventoryException $e) {
            $this->assertStringContainsString('melebihi sisa PO', $e->getMessage());
        }
        $svc->receive(['purchase_order_id' => $po->id, 'date' => now()->toDateString(), 'items' => [['purchase_order_item_id' => $poItem->id, 'product_id' => $a->id, 'qty' => 6]]]);
        $this->assertSame('received', $po->fresh()->status);

        $this->bank->forceFill(['balance' => 100000])->save();
        $svc->pay($inv, ['amount' => 10000, 'cash_account_id' => $this->bank->id]);
        $this->assertSame('partial', $inv->fresh()->payment_status);
        $this->assertSame('90000.00', $this->bank->fresh()->balance);

        $ret = $svc->returnGoods($inv->fresh(), ['reason' => 'Cacat', 'settlement' => 'reduce_payable', 'items' => [['goods_receipt_item_id' => $gr->items->first()->id, 'qty' => 2]]]);
        $this->assertSame('11100.00', $ret->total);
        $this->assertSame('1100.00', $inv->fresh()->balance_due);
        $this->assertSame('8.0000', $a->fresh()->stock_qty);
    }

    public function test_pos_session_close_records_difference(): void
    {
        $a = $this->product('A', '5000');
        $this->stock($a, '10', '3000');
        $s = $this->openSession(); // modal 100.000
        app(SaleService::class)->create(['source' => 'pos', 'warehouse_id' => $this->wh->id, 'pos_session_id' => $s->id,
            'items' => [['product_id' => $a->id, 'qty' => 2]], 'payments' => [['payment_method_id' => $this->cash->id, 'amount' => 10000]]]);

        $svc = app(PosSessionService::class);
        $this->assertSame('110000.00', $svc->expectedCash($s));
        $closed = $svc->close($s, '109000', 'Kurang seribu');
        $this->assertSame('-1000.00', $closed->difference);
        $this->assertSame('9000.00', $this->drawer->fresh()->balance);

        $this->expectExceptionMessage('Sesi kasir');
        app(SaleService::class)->create(['source' => 'pos', 'warehouse_id' => $this->wh->id, 'pos_session_id' => $s->id,
            'items' => [['product_id' => $a->id, 'qty' => 1]], 'payments' => [['payment_method_id' => $this->cash->id, 'amount' => 5000]]]);
    }

    public function test_cashier_cannot_override_price_or_discount(): void
    {
        $cashier = $this->userWithRole('cashier');
        $this->actingAs($cashier);
        $a = $this->product('A', '5000');
        $this->actingAs($this->user);
        $this->stock($a, '5', '3000');
        $this->actingAs($cashier);
        $s = $this->openSession();

        $sale = app(SaleService::class)->create(['source' => 'pos', 'warehouse_id' => $this->wh->id, 'pos_session_id' => $s->id,
            'items' => [['product_id' => $a->id, 'qty' => 1, 'unit_price' => 1, 'discount' => 4000]], 'payments' => [['payment_method_id' => $this->cash->id, 'amount' => 5000]]]);
        $this->assertSame('5000.00', $sale->total, 'Harga & diskon dari klien diabaikan tanpa izin');

        BusinessSetting::create(['business_id' => $cashier->business_id, 'key' => 'rounding_enabled', 'value' => true]);
        $this->expectExceptionMessage('tidak berwenang memberi diskon');
        app(SaleService::class)->create(['source' => 'pos', 'warehouse_id' => $this->wh->id, 'pos_session_id' => $s->id, 'discount_amount' => 500,
            'items' => [['product_id' => $a->id, 'qty' => 1]], 'payments' => [['payment_method_id' => $this->cash->id, 'amount' => 5000]]]);
    }
}
