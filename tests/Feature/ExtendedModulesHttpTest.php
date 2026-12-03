<?php

namespace Tests\Feature;

use App\Models\Bom;
use App\Models\CashAccount;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\DownPayment;
use App\Models\FixedAsset;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Production;
use App\Models\PurchaseRequest;
use App\Models\Sale;
use App\Models\SalesOrder;
use App\Models\Supplier;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExtendedModulesHttpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['business_defaults.proof_required' => false]); // kewajiban bukti diuji di ProofsTest
        $this->actingAs($this->userWithRole('admin'));
    }

    private function product(string $sku, float $price): Product
    {
        $p = Product::create(['sku' => $sku, 'name' => "Produk {$sku}", 'base_unit_id' => $this->unit()->id, 'selling_price' => $price]);
        $p->units()->create(['unit_id' => $p->base_unit_id, 'conversion' => 1, 'is_base' => true]);

        return $p;
    }

    public function test_pages_render_and_flows_through_http(): void
    {
        $wh = Warehouse::create(['code' => 'GU', 'name' => 'Gudang', 'is_default' => true]);
        $kas = CashAccount::create(['code' => 'KAS', 'name' => 'Kas', 'type' => 'cash']);
        PaymentMethod::create(['code' => 'KREDIT', 'name' => 'Tempo', 'type' => 'credit']);
        $cust = Customer::create(['code' => 'C1', 'name' => 'Toko Maju', 'term_type' => 'credit', 'term_days' => 30]);
        $sup = Supplier::create(['code' => 'S1', 'name' => 'Supplier']);
        $p = $this->product('A', 20000);
        $this->post('/inventory/in', ['source' => 'opening', 'date' => now()->toDateString(), 'warehouse_id' => $wh->id, 'post' => true,
            'items' => json_encode([['product_id' => $p->id, 'qty' => 50, 'unit_price' => 12000]])])->assertSessionHasNoErrors();

        foreach (['/sales-docs/quotations', '/sales-docs/orders', '/sales-docs/quotations/create', '/sales-docs/orders/create', '/deliveries', '/finance/down-payments',
            '/finance/down-payments?party_type=supplier', '/finance/assets', '/purchases/requests', '/purchases/requests/create', '/purchases/consignments',
            '/production', '/production/boms', '/reports/sales-bonus'] as $url) {
            $this->get($url)->assertOk();
        }

        // penawaran → SO → DO → faktur
        $this->post('/sales-docs/quotations', ['customer_id' => $cust->id, 'warehouse_id' => $wh->id, 'date' => now()->toDateString(),
            'items' => [['product_id' => $p->id, 'qty' => 5, 'unit_price' => 20000]]])->assertRedirect();
        $q = SalesOrder::where('kind', 'quotation')->first();
        $this->get("/sales-orders/{$q->id}")->assertOk()->assertInertia(fn ($pg) => $pg->where('can.convert', true));
        $this->get("/print/order/{$q->id}")->assertOk()->assertSee('PENAWARAN HARGA');
        $this->post("/sales-orders/{$q->id}/convert")->assertRedirect();
        $so = SalesOrder::where('kind', 'order')->first();
        $this->post("/sales-orders/{$so->id}/deliver", ['date' => now()->toDateString(), 'items' => [['sales_order_item_id' => $so->items[0]->id, 'qty' => 5]]])->assertRedirect();
        $d = Delivery::first();
        $this->get("/deliveries/{$d->id}")->assertOk();
        $this->get("/print/delivery/{$d->id}")->assertOk()->assertSee('SURAT JALAN');
        $this->post("/deliveries/{$d->id}/invoice", ['payments' => [['payment_method_id' => PaymentMethod::where('code', 'KREDIT')->value('id'), 'amount' => 1]]])->assertRedirect();
        $sale = Sale::where('delivery_id', $d->id)->first();
        $this->assertSame('100000.00', $sale->balance_due);

        // uang muka pelanggan dipakai untuk faktur itu
        $this->post('/finance/down-payments', ['party_type' => 'customer', 'customer_id' => $cust->id, 'date' => now()->toDateString(), 'amount' => 40000, 'cash_account_id' => $kas->id])->assertSessionHasNoErrors();
        $dp = DownPayment::first();
        $this->getJson("/finance/down-payments/{$dp->id}/invoices")->assertJsonPath('0.id', $sale->id);
        $this->post("/finance/down-payments/{$dp->id}/apply", ['invoice_id' => $sale->id, 'amount' => 40000])->assertSessionHasNoErrors();
        $this->assertSame('60000.00', $sale->fresh()->balance_due);

        // permintaan pembelian
        $this->post('/purchases/requests', ['date' => now()->toDateString(), 'warehouse_id' => $wh->id, 'submit' => true, 'items' => [['product_id' => $p->id, 'qty' => 10, 'supplier_id' => $sup->id]]])->assertRedirect();
        $pr = PurchaseRequest::first();
        $this->post("/purchases/requests/{$pr->id}/approve")->assertSessionHasNoErrors();
        $this->post("/purchases/requests/{$pr->id}/convert")->assertRedirect();
        $this->assertSame('ordered', $pr->fresh()->status);

        // resep & produksi
        $cake = $this->product('KUE', 30000);
        $this->post('/production/boms', ['name' => 'Kue', 'product_id' => $cake->id, 'output_qty' => 2, 'overhead_cost' => 1000, 'items' => [['product_id' => $p->id, 'qty' => 1]]])->assertSessionHasNoErrors();
        $this->post('/production', ['bom_id' => Bom::first()->id, 'warehouse_id' => $wh->id, 'date' => now()->toDateString(), 'batches' => 3, 'post' => true])->assertRedirect();
        $this->assertSame('6.0000', $cake->fresh()->stock_qty);
        $this->get('/production/'.Production::first()->id)->assertOk();

        // aset tetap
        $this->post('/finance/assets', ['name' => 'Etalase', 'acquisition' => 'payable', 'acquisition_date' => now()->startOfMonth()->toDateString(),
            'cost' => 1200000, 'useful_life_months' => 12])->assertSessionHasNoErrors();
        $this->post('/finance/assets/depreciate', ['period' => now()->format('Y-m')])->assertSessionHas('success');
        $this->assertSame('100000.00', FixedAsset::first()->accumulated_depreciation);
        $this->get('/finance/assets/'.FixedAsset::first()->id)->assertOk();

        // konsinyasi
        $titip = $this->product('TTP', 9000);
        $this->post('/purchases/consignments/receipt', ['supplier_id' => $sup->id, 'warehouse_id' => $wh->id, 'date' => now()->toDateString(),
            'items' => [['product_id' => $titip->id, 'qty' => 5, 'unit_cost' => 6000]]])->assertSessionHasNoErrors();
        $this->assertSame('5.0000', $titip->fresh()->stock_qty);
        $this->get("/purchases/consignments?supplier_id={$sup->id}")->assertOk();
    }

    public function test_permissions(): void
    {
        $this->actingAs($this->userWithRole('cashier'));
        foreach (['/sales-docs/quotations/create', '/finance/down-payments', '/finance/assets', '/purchases/requests', '/production', '/production/boms'] as $url) {
            $this->get($url)->assertForbidden();
        }
        $this->actingAs($this->userWithRole('inventory_staff'));
        $this->get('/production')->assertOk();
        $this->get('/purchases/requests/create')->assertOk();
        $this->get('/finance/assets')->assertForbidden();
    }
}
