<?php

namespace Tests\Feature;

use App\Domain\Accounting\AccountingReports;
use App\Domain\Accounting\CashVoucherService;
use App\Domain\Accounting\FixedAssetService;
use App\Domain\Finance\DownPaymentService;
use App\Domain\Inventory\InventoryException;
use App\Domain\Inventory\ProductionService;
use App\Domain\Purchasing\ConsignmentService;
use App\Domain\Purchasing\PurchaseRequestService;
use App\Domain\Purchasing\PurchasingService;
use App\Domain\Sales\SaleService;
use App\Domain\Sales\SalesOrderService;
use App\Domain\Support\Dec;
use App\Models\Account;
use App\Models\CashAccount;
use App\Models\Customer;
use App\Models\JournalEntryLine;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\PurchaseInvoice;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExtendedModulesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Warehouse $wh;

    private CashAccount $kas;

    private Customer $cust;

    private Supplier $sup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->userWithRole('admin');
        $this->actingAs($this->admin);
        $this->wh = Warehouse::create(['code' => 'GU', 'name' => 'Gudang', 'is_default' => true]);
        $this->kas = CashAccount::create(['code' => 'KAS', 'name' => 'Kas', 'type' => 'cash']);
        PaymentMethod::create(['code' => 'CASH', 'name' => 'Tunai', 'type' => 'cash', 'cash_account_id' => $this->kas->id]);
        PaymentMethod::create(['code' => 'KREDIT', 'name' => 'Tempo', 'type' => 'credit']);
        $this->cust = Customer::create(['code' => 'C1', 'name' => 'Toko Maju', 'term_type' => 'credit', 'term_days' => 30]);
        $this->sup = Supplier::create(['code' => 'S1', 'name' => 'Supplier Jaya', 'term_type' => 'credit', 'term_days' => 14]);
        app(CashVoucherService::class)->create(['type' => 'opening', 'date' => now()->toDateString(), 'cash_account_id' => $this->kas->id, 'amount' => 50000000, 'description' => 'Modal']);
    }

    private function product(string $sku, float $price = 10000, string $type = 'goods'): Product
    {
        $p = Product::create(['sku' => $sku, 'name' => "Produk {$sku}", 'type' => $type, 'base_unit_id' => $this->unit()->id, 'selling_price' => $price]);
        $p->units()->create(['unit_id' => $p->base_unit_id, 'conversion' => 1, 'is_base' => true]);

        return $p;
    }

    private function stockIn(Product $p, float $qty, float $cost): void
    {
        app(PurchasingService::class)->receive(['supplier_id' => $this->sup->id, 'warehouse_id' => $this->wh->id, 'date' => now()->toDateString(),
            'items' => [['product_id' => $p->id, 'qty' => $qty, 'unit_price' => $cost]]]);
    }

    private function gl(string $key): string
    {
        $id = Account::where('system_key', $key)->value('id');

        return Dec::sub(JournalEntryLine::where('account_id', $id)->sum('debit'), JournalEntryLine::where('account_id', $id)->sum('credit'), 2);
    }

    private function assertBalanced(): void
    {
        $this->assertSame('0.00', Dec::sub(JournalEntryLine::sum('debit'), JournalEntryLine::sum('credit'), 2));
        $this->assertTrue(app(AccountingReports::class)->balanceSheet(now()->toDateString())['balanced']);
    }

    public function test_customer_and_supplier_down_payments(): void
    {
        $dps = app(DownPaymentService::class);
        $dp = $dps->create(['party_type' => 'customer', 'customer_id' => $this->cust->id, 'date' => now()->toDateString(), 'amount' => 300000, 'cash_account_id' => $this->kas->id]);
        $this->assertSame('50300000.00', $this->kas->fresh()->balance);
        $this->assertSame('-300000.00', $this->gl('customer_deposit'), 'Uang muka pelanggan = kewajiban, bukan pendapatan');
        $this->assertSame('0.00', app(AccountingReports::class)->profitLoss(now()->toDateString(), now()->toDateString())['net_sales']);

        $p = $this->product('A', 100000);
        $this->stockIn($p, 10, 60000);
        $sale = app(SaleService::class)->create(['source' => 'invoice', 'warehouse_id' => $this->wh->id, 'customer_id' => $this->cust->id,
            'items' => [['product_id' => $p->id, 'qty' => 5]], 'payments' => [['payment_method_id' => PaymentMethod::where('code', 'KREDIT')->value('id'), 'amount' => 500000]]]);
        $dps->apply($dp, $sale, '300000');
        $this->assertSame('200000.00', $sale->fresh()->balance_due);
        $this->assertSame('partial', $sale->fresh()->payment_status);
        $this->assertSame('used', $dp->fresh()->status);
        $this->assertSame('0.00', $this->gl('customer_deposit'));
        $this->assertSame('200000.00', $this->gl('receivable'));
        try {
            $dps->apply($dp, $sale, '1');
            $this->fail('uang muka sudah habis');
        } catch (InventoryException) {
        }
        $this->expectExceptionObject(new InventoryException('Uang muka sudah dipakai untuk faktur; tidak bisa dibatalkan.'));
        try {
            $dps->void($dp->fresh(), 'salah');
        } finally {
            // uang muka supplier dipakai untuk faktur pembelian
            $sdp = $dps->create(['party_type' => 'supplier', 'supplier_id' => $this->sup->id, 'date' => now()->toDateString(), 'amount' => 100000, 'cash_account_id' => $this->kas->id]);
            $inv = PurchaseInvoice::first();
            $dps->apply($sdp, $inv, '100000');
            $this->assertSame('500000.00', $inv->fresh()->balance_due); // 600.000 − 100.000
            $this->assertSame('0.00', $this->gl('supplier_advance'));
            $this->assertBalanced();
        }
    }

    public function test_quotation_order_delivery_invoice_flow(): void
    {
        $p = $this->product('B', 20000);
        $this->stockIn($p, 20, 12000);
        $so = app(SalesOrderService::class);
        $q = $so->save('quotation', ['customer_id' => $this->cust->id, 'warehouse_id' => $this->wh->id, 'date' => now()->toDateString(),
            'valid_until' => now()->addDays(7)->toDateString(), 'discount_amount' => 10000, 'items' => [['product_id' => $p->id, 'qty' => 10, 'unit_price' => 19000, 'discount' => 0]]]);
        $this->assertSame('180000.00', $q->total); // 190.000 − 10.000
        $order = $so->convertToOrder($q);
        $this->assertSame('accepted', $q->fresh()->status);
        $this->assertSame('open', $order->status);
        $this->assertSame('20.0000', $p->fresh()->stock_qty, 'SO belum mengurangi stok');

        $d1 = $so->deliver($order, ['date' => now()->toDateString(), 'items' => [['sales_order_item_id' => $order->items[0]->id, 'qty' => 4]]]);
        $this->assertSame('16.0000', $p->fresh()->stock_qty);
        $this->assertSame('partial', $order->fresh()->status);
        $this->assertSame('48000.00', $d1->cost_amount);
        $this->assertSame('48000.00', $this->gl('goods_delivered'));
        try {
            $so->deliver($order, ['date' => now()->toDateString(), 'items' => [['sales_order_item_id' => $order->items[0]->id, 'qty' => 7]]]);
            $this->fail('melebihi sisa pesanan');
        } catch (InventoryException) {
        }

        $sale = $so->invoice($d1, ['payments' => [['payment_method_id' => PaymentMethod::where('code', 'KREDIT')->value('id'), 'amount' => 1]]]);
        $this->assertSame('16.0000', $p->fresh()->stock_qty, 'Faktur dari DO tidak mengurangi stok lagi');
        $this->assertSame('72000.00', $sale->total, '4 × 19.000 − diskon proporsional 4.000');
        $this->assertSame('48000.00', $sale->cogs_amount);
        $this->assertSame('0.00', $this->gl('goods_delivered'));
        $this->assertSame('invoiced', $d1->fresh()->status);
        $this->expectException(InventoryException::class);
        try {
            $so->voidDelivery($d1->fresh(), 'coba');
        } finally {
            app(SaleService::class)->void($sale, 'salah harga');
            $this->assertSame('posted', $d1->fresh()->status, 'Faktur batal → DO bisa ditagih ulang');
            $so->voidDelivery($d1->fresh(), 'batal kirim');
            $this->assertSame('20.0000', $p->fresh()->stock_qty);
            $this->assertSame('open', $order->fresh()->status);
            $this->assertBalanced();
        }
    }

    public function test_purchase_request_to_orders_per_supplier(): void
    {
        $sup2 = Supplier::create(['code' => 'S2', 'name' => 'Supplier Dua']);
        $a = $this->product('PA');
        $b = $this->product('PB');
        $staff = $this->userWithRole('purchasing_staff');
        $this->actingAs($staff);
        $prs = app(PurchaseRequestService::class);
        $pr = $prs->save(['date' => now()->toDateString(), 'warehouse_id' => $this->wh->id, 'submit' => true, 'items' => [
            ['product_id' => $a->id, 'qty' => 10, 'supplier_id' => $this->sup->id], ['product_id' => $b->id, 'qty' => 5, 'supplier_id' => $sup2->id]]]);
        $this->assertSame('submitted', $pr->status);
        $this->actingAs($this->admin);
        $prs->decide($pr, 'approve');
        $orders = $prs->toPurchaseOrders($pr->fresh());
        $this->assertCount(2, $orders);
        $this->assertSame('ordered', $pr->fresh()->status);
        $this->assertSame($pr->id, $orders[0]->fresh()->purchase_request_id);
        $this->expectException(InventoryException::class);
        $prs->toPurchaseOrders($pr->fresh());
    }

    public function test_production_with_bom(): void
    {
        $flour = $this->product('TEPUNG', 0, 'raw_material');
        $sugar = $this->product('GULA', 0, 'raw_material');
        $cake = $this->product('KUE', 25000);
        $this->stockIn($flour, 10, 12000);
        $this->stockIn($sugar, 5, 15000);
        $svc = app(ProductionService::class);
        $bom = $svc->saveBom(['name' => 'Kue bolu', 'product_id' => $cake->id, 'output_qty' => 10, 'overhead_cost' => 20000,
            'items' => [['product_id' => $flour->id, 'qty' => 2], ['product_id' => $sugar->id, 'qty' => 1]]]);
        $prod = $svc->create(['bom_id' => $bom->id, 'warehouse_id' => $this->wh->id, 'date' => now()->toDateString(), 'batches' => 2, 'post' => true]);

        // bahan: 4 × 12.000 + 2 × 15.000 = 78.000; overhead 40.000 → 118.000 / 20 kue = 5.900
        $this->assertSame('posted', $prod->status);
        $this->assertSame('78000.00', $prod->material_cost);
        $this->assertSame('5900.0000', $prod->unit_cost);
        $this->assertSame('6.0000', $flour->fresh()->stock_qty);
        $this->assertSame('20.0000', $cake->fresh()->stock_qty);
        $this->assertSame('5900.0000', $cake->fresh()->current_cost);
        $this->assertSame('-40000.00', $this->gl('production_applied'));
        $svc->void($prod->fresh(), 'salah resep');
        $this->assertSame('0.0000', $cake->fresh()->stock_qty);
        $this->assertSame('10.0000', $flour->fresh()->stock_qty);
        $this->assertBalanced();
    }

    public function test_fixed_asset_depreciation_and_disposal(): void
    {
        $svc = app(FixedAssetService::class);
        $asset = $svc->create(['name' => 'Kulkas display', 'acquisition' => 'cash', 'cash_account_id' => $this->kas->id, 'acquisition_date' => '2026-01-15',
            'cost' => 12000000, 'residual_value' => 0, 'useful_life_months' => 12]);
        $this->assertSame('38000000.00', $this->kas->fresh()->balance);
        $r = $svc->depreciate('2026-03');
        $this->assertSame('3000000.00', $r['amount']); // Jan–Mar
        $this->assertSame('3000000.00', $asset->fresh()->accumulated_depreciation);
        $this->assertSame(0, $svc->depreciate('2026-03')['months'], 'Idempoten per bulan');
        $svc->depreciate('2027-06'); // berhenti di umur 12 bulan
        $this->assertSame('12000000.00', $asset->fresh()->accumulated_depreciation);
        $this->assertSame('0.00', $asset->fresh()->bookValue());

        $b = $svc->create(['name' => 'Etalase', 'acquisition' => 'opening', 'acquisition_date' => '2025-01-01', 'cost' => 6000000, 'accumulated_depreciation' => 1000000,
            'useful_life_months' => 60, 'depreciation_start' => '2026-01-01']);
        $svc->dispose($b, ['date' => now()->toDateString(), 'proceeds' => 4000000, 'cash_account_id' => $this->kas->id]);
        $this->assertSame('-1000000.00', Dec::neg($this->gl('asset_loss'), 2), 'Nilai buku 5 jt dijual 4 jt → rugi 1 jt');
        $this->assertSame('disposed', $b->fresh()->status);
        $this->assertBalanced();
    }

    public function test_consignment_receive_sell_settle_return(): void
    {
        $p = $this->product('TITIP', 8000);
        $svc = app(ConsignmentService::class);
        $svc->receive(['supplier_id' => $this->sup->id, 'warehouse_id' => $this->wh->id, 'date' => now()->toDateString(), 'items' => [['product_id' => $p->id, 'qty' => 10, 'unit_cost' => 5000]]]);
        $this->assertSame($this->sup->id, $p->fresh()->consignor_id);
        $this->assertSame('-50000.00', $this->gl('consignment_liability'));

        app(SaleService::class)->create(['source' => 'invoice', 'warehouse_id' => $this->wh->id, 'customer_id' => $this->cust->id,
            'items' => [['product_id' => $p->id, 'qty' => 4]], 'payments' => [['payment_method_id' => PaymentMethod::where('code', 'CASH')->value('id'), 'amount' => 32000]]]);
        $sold = $svc->sold($this->sup, now()->startOfMonth()->toDateString(), now()->toDateString());
        $this->assertSame('4.0000', $sold[0]['qty']);
        $this->assertSame('20000.00', $sold[0]['total']);

        $st = $svc->settle($this->sup, now()->startOfMonth()->toDateString(), now()->toDateString(), now()->toDateString());
        $this->assertSame('20000.00', $st->invoice->balance_due);
        $this->assertSame('-30000.00', $this->gl('consignment_liability'));
        try {
            $svc->settle($this->sup, now()->toDateString(), now()->toDateString(), now()->toDateString());
            $this->fail('periode bertumpuk');
        } catch (InventoryException) {
        }
        $svc->returnGoods(['supplier_id' => $this->sup->id, 'warehouse_id' => $this->wh->id, 'date' => now()->toDateString(), 'items' => [['product_id' => $p->id, 'qty' => 3]]]);
        $this->assertSame('-15000.00', $this->gl('consignment_liability'), 'Sisa 3 titipan = 15.000');
        $this->assertSame('3.0000', $p->fresh()->stock_qty);
        app(PurchasingService::class)->pay($st->invoice, ['amount' => 20000, 'cash_account_id' => $this->kas->id]);
        $this->assertBalanced();
    }
}
