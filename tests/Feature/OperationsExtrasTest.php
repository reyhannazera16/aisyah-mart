<?php

namespace Tests\Feature;

use App\Domain\Accounting\CashVoucherService;
use App\Domain\Inventory\InventoryException;
use App\Domain\Purchasing\PurchasingService;
use App\Domain\Reports\ReportCatalog;
use App\Domain\Sales\SalesOrderService;
use App\Models\Brand;
use App\Models\Business;
use App\Models\BusinessSetting;
use App\Models\CashAccount;
use App\Models\Customer;
use App\Models\ExpenseCategory;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductPriceHistory;
use App\Models\SalesOrder;
use App\Models\StockRequest;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OperationsExtrasTest extends TestCase
{
    use RefreshDatabase;

    private Warehouse $wh;

    protected function setUp(): void
    {
        parent::setUp();
        config(['business_defaults.proof_required' => false]);
        $this->actingAs($this->userWithRole('admin'));
        $this->wh = Warehouse::create(['code' => 'GU', 'name' => 'Gudang Pusat', 'is_default' => true]);
    }

    private function product(string $sku, float $price = 10000): Product
    {
        $p = Product::create(['sku' => $sku, 'name' => "Produk {$sku}", 'base_unit_id' => $this->unit()->id, 'selling_price' => $price]);
        $p->units()->create(['unit_id' => $p->base_unit_id, 'conversion' => 1, 'is_base' => true]);

        return $p;
    }

    public function test_stock_request_becomes_approved_transfer(): void
    {
        $p = $this->product('A');
        app(PurchasingService::class)->receive(['supplier_id' => Supplier::create(['code' => 'S', 'name' => 'S'])->id, 'warehouse_id' => $this->wh->id, 'date' => now()->toDateString(),
            'items' => [['product_id' => $p->id, 'qty' => 20, 'unit_price' => 5000]]]);
        $toko = Warehouse::create(['code' => 'TK', 'name' => 'Toko Cabang']);

        $staff = $this->userWithRole('inventory_staff');
        $this->actingAs($staff)->post('/inventory/requests', ['date' => now()->toDateString(), 'warehouse_id' => $toko->id, 'submit' => true,
            'items' => [['product_id' => $p->id, 'qty' => 8]]])->assertSessionHasNoErrors();
        $req = StockRequest::firstOrFail();
        $this->assertSame('submitted', $req->status);
        $this->get('/inventory/requests')->assertOk()->assertInertia(fn ($pg) => $pg->where('rows.data.0.items.0.stock.'.$this->wh->id, '20.0000'));
        $this->post("/inventory/requests/{$req->id}/approve", ['source_warehouse_id' => $this->wh->id])->assertForbidden();

        $this->actingAs($this->userWithRole('manager'));
        $this->post("/inventory/requests/{$req->id}/approve", ['source_warehouse_id' => $toko->id])->assertSessionHas('error'); // sama dengan peminta
        $this->post("/inventory/requests/{$req->id}/approve", ['source_warehouse_id' => $this->wh->id, 'qty' => [$req->items[0]->id => 5]])->assertRedirect();
        $req->refresh();
        $this->assertSame('fulfilled', $req->status);
        $t = StockTransfer::with('items')->findOrFail($req->stock_transfer_id);
        $this->assertSame('approved', $t->status, 'transfer langsung disetujui');
        $this->assertSame((int) $this->wh->id, (int) $t->from_warehouse_id);
        $this->assertSame((int) $toko->id, (int) $t->to_warehouse_id);
        $this->assertSame('5.0000', $t->items[0]->qty_requested);
    }

    public function test_bulk_product_actions(): void
    {
        $a = $this->product('A', 10000);
        $b = $this->product('B', 12345);
        $c = $this->product('C', 9000);
        $cat = ProductCategory::create(['name' => 'Minuman']);
        $brand = Brand::create(['name' => 'Merek X']);

        $this->post('/products-bulk', ['action' => 'category', 'scope' => 'ids', 'ids' => [$a->id, $b->id], 'category_id' => $cat->id])->assertSessionHas('success', '2 produk diperbarui.');
        $this->assertSame($cat->id, $a->fresh()->category_id);
        $this->assertNull($c->fresh()->category_id);
        $this->post('/products-bulk', ['action' => 'brand', 'scope' => 'filter', 'filters' => ['category_id' => $cat->id], 'brand_id' => $brand->id])->assertSessionHas('success');
        $this->assertSame($brand->id, $b->fresh()->brand_id);
        $this->assertNull($c->fresh()->brand_id);

        $this->post('/products-bulk', ['action' => 'price', 'scope' => 'ids', 'ids' => [$a->id, $b->id], 'price_mode' => 'percent', 'price_value' => 10, 'rounding' => 500]);
        $this->assertSame('11000.00', $a->fresh()->selling_price);
        $this->assertSame('14000.00', $b->fresh()->selling_price); // 13.579,5 → dibulatkan ke atas kelipatan 500
        $this->assertSame(2, ProductPriceHistory::where('source', 'Ubah harga massal')->count());

        $this->post('/products-bulk', ['action' => 'deactivate', 'scope' => 'ids', 'ids' => [$c->id]]);
        $this->assertFalse($c->fresh()->is_active);
        $this->get('/products')->assertInertia(fn ($pg) => $pg->where('total', 2)->where('can.update_price', true));

        $this->actingAs($this->userWithRole('inventory_staff')); // boleh ubah produk, tidak boleh ubah harga
        $this->post('/products-bulk', ['action' => 'price', 'scope' => 'ids', 'ids' => [$a->id], 'price_mode' => 'set', 'price_value' => 1])->assertForbidden();
    }

    public function test_sales_order_approval_by_threshold_and_credit_limit(): void
    {
        $sales = $this->userWithRole('sales');
        $bid = $sales->business_id ?? Business::first()->id;
        foreach (['sales_order_approval' => true, 'sales_order_approval_threshold' => 1000000] as $k => $v) {
            BusinessSetting::updateOrCreate(['business_id' => $bid, 'key' => $k], ['value' => $v]);
        }
        $p = $this->product('SO', 100000);
        $cust = Customer::create(['code' => 'C', 'name' => 'Toko Besar', 'term_type' => 'credit', 'term_days' => 30, 'credit_limit' => 5000000]);
        $order = fn ($qty) => ['customer_id' => $cust->id, 'warehouse_id' => $this->wh->id, 'date' => now()->toDateString(), 'items' => [['product_id' => $p->id, 'qty' => $qty, 'unit_price' => 100000]]];

        $this->actingAs($sales);
        $svc = app(SalesOrderService::class);
        $small = $svc->save('order', $order(5));      // 500.000 < batas
        $this->assertSame('open', $small->status);
        $big = $svc->save('order', $order(20));       // 2.000.000 ≥ batas
        $this->assertSame('pending', $big->status);
        $this->assertStringContainsString('1.000.000', $big->approval_reason);
        $this->get("/sales-orders/{$big->id}")->assertOk()->assertInertia(fn ($pg) => $pg->where('can.deliver', false)->where('can.approve', false));
        try {
            $svc->deliver($big, ['date' => now()->toDateString(), 'items' => [['sales_order_item_id' => $big->items[0]->id, 'qty' => 1]]]);
            $this->fail('SO menunggu persetujuan tidak boleh dikirim');
        } catch (InventoryException) {
        }
        $this->post("/sales-orders/{$big->id}/approve")->assertForbidden();

        $this->actingAs($this->userWithRole('manager'));
        $this->post("/sales-orders/{$big->id}/approve")->assertSessionHas('success');
        $this->assertSame('open', $big->fresh()->status);
        $this->assertNotNull($big->fresh()->approved_by);
        // manager membuat SO besar sendiri → langsung terbuka (punya izin setuju)
        $this->assertSame('open', $svc->save('order', $order(30))->status);

        // limit kredit: piutang + SO melebihi limit
        $cust->update(['credit_limit' => 300000]);
        $this->actingAs($sales);
        $over = $svc->save('order', $order(4)); // 400.000 > limit 300.000
        $this->assertSame('pending', $over->status);
        $this->assertStringContainsString('limit kredit', $over->approval_reason);
        $this->assertSame(1, SalesOrder::where('status', 'pending')->count());
    }

    public function test_worksheet_balances(): void
    {
        $kas = CashAccount::create(['code' => 'KAS', 'name' => 'Kas', 'type' => 'cash']);
        $v = app(CashVoucherService::class);
        $v->create(['type' => 'opening', 'date' => now()->toDateString(), 'cash_account_id' => $kas->id, 'amount' => 1000000, 'description' => 'Modal']);
        $v->create(['type' => 'expense', 'date' => now()->toDateString(), 'cash_account_id' => $kas->id, 'expense_category_id' => ExpenseCategory::first()->id,
            'amount' => 250000, 'description' => 'Listrik']);
        $r = app(ReportCatalog::class)->run('ledger-worksheet', [], User::first());
        $t = $r['totals'];
        $this->assertSame($t['tb_dr'], $t['tb_cr'], 'neraca saldo seimbang');
        $this->assertSame($t['pl_dr'], $t['pl_cr'], 'kolom laba rugi seimbang setelah baris laba/rugi');
        $this->assertSame($t['bs_dr'], $t['bs_cr'], 'kolom neraca seimbang');
        $this->assertSame('Rugi periode berjalan', collect($r['rows'])->last()['name']);
    }
}
