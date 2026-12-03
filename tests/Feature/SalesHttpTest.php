<?php

namespace Tests\Feature;

use App\Domain\Purchasing\PurchasingService;
use App\Models\CashAccount;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\PurchaseInvoice;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SalesHttpTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private Warehouse $wh;

    private Product $product;

    private PaymentMethod $cash;

    private CashAccount $drawer;

    protected function setUp(): void
    {
        parent::setUp();
        $admin = $this->userWithRole('admin');
        $this->actingAs($admin);
        $this->wh = Warehouse::create(['code' => 'GU', 'name' => 'Gudang']);
        $this->drawer = CashAccount::create(['code' => 'LACI', 'name' => 'Laci', 'type' => 'cash']);
        $this->cash = PaymentMethod::create(['code' => 'CASH', 'name' => 'Tunai', 'type' => 'cash', 'cash_account_id' => $this->drawer->id]);
        $this->product = Product::create(['sku' => 'TB', 'name' => 'Teh Botol', 'base_unit_id' => $this->unit()->id, 'selling_price' => 5000]);
        $this->product->units()->create(['unit_id' => $this->product->base_unit_id, 'conversion' => 1, 'is_base' => true, 'barcode' => '899']);
        $supplier = Supplier::create(['code' => 'S', 'name' => 'Supplier']);
        app(PurchasingService::class)->receive(['supplier_id' => $supplier->id, 'warehouse_id' => $this->wh->id, 'date' => now()->toDateString(),
            'items' => [['product_id' => $this->product->id, 'qty' => 20, 'unit_price' => 3000]]]);

        $this->cashier = $this->userWithRole('cashier');
        $this->actingAs($this->cashier);
    }

    private function checkout(string $key)
    {
        return $this->withHeaders(['X-Idempotency-Key' => $key])->postJson('/pos/checkout', [
            'items' => [['product_id' => $this->product->id, 'qty' => 2]],
            'payments' => [['payment_method_id' => $this->cash->id, 'amount' => 20000]],
        ]);
    }

    public function test_pos_flow_with_idempotent_checkout(): void
    {
        $this->get('/pos')->assertOk()->assertInertia(fn ($p) => $p->where('session', null));
        $this->post('/pos/open', ['warehouse_id' => $this->wh->id, 'cash_account_id' => $this->drawer->id, 'opening_cash' => 50000])->assertSessionHas('success');

        $this->postJson('/pos/quote', ['items' => [['product_id' => $this->product->id, 'qty' => 2]]])->assertOk()->assertJsonPath('total', '10000.00');

        $first = $this->checkout('k-1')->assertOk()->assertJsonPath('change', '10000.00');
        $this->checkout('k-1')->assertOk()->assertHeader('X-Idempotent-Replay', '1')->assertJsonPath('number', $first->json('number'));
        $this->assertSame(1, Sale::count(), 'Klik ganda tidak membuat transaksi dobel');
        $this->assertSame('18.0000', $this->product->fresh()->stock_qty);

        $sale = Sale::first();
        $this->get("/sales/{$sale->id}/print?paper=58mm")->assertOk()->assertSee($sale->number)->assertSeeInOrder(['Tunai', '20.000', 'Kembali', '10.000']);
        $this->get("/sales/{$sale->id}/print?paper=A4")->assertOk()->assertSee('INVOICE');
        $this->get('/receipts/lookup?code='.$sale->receipt->number)->assertOk()->assertJsonPath('results.0.number', $sale->number);
        $this->get('/receipts/lookup?code=899')->assertOk()->assertJsonPath('results.0.id', $sale->id);

        // kasir tidak boleh membatalkan transaksi
        $this->flushHeaders()->post("/sales/{$sale->id}/void", ['reason' => 'coba batal'])->assertForbidden();
    }

    public function test_checkout_without_session_or_stock_fails_gracefully(): void
    {
        $this->checkout('k-2')->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Buka kasir'));
        $this->post('/pos/open', ['warehouse_id' => $this->wh->id, 'cash_account_id' => $this->drawer->id, 'opening_cash' => 0]);
        $this->withHeaders(['X-Idempotency-Key' => 'k-3'])->postJson('/pos/checkout', [
            'items' => [['product_id' => $this->product->id, 'qty' => 50]],
            'payments' => [['payment_method_id' => $this->cash->id, 'amount' => 250000]],
        ])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'tidak cukup'));
        $this->assertSame(0, Sale::count());
    }

    public function test_back_office_pages_render_for_admin(): void
    {
        $this->actingAs($this->userWithRole('admin'));
        foreach (['/sales', '/sales/create', '/pos/sessions', '/promotions', '/receipts', '/receipts/scan', '/purchases/orders', '/purchases/orders/create',
            '/purchases/receipts', '/purchases/receipts/create', '/purchases/invoices', '/products-labels', '/master/cash-accounts', '/dashboard'] as $url) {
            $this->get($url)->assertOk();
        }
        $inv = PurchaseInvoice::first();
        $this->get("/purchases/invoices/{$inv->id}")->assertOk();
    }

    public function test_cashier_cannot_access_purchasing(): void
    {
        $this->get('/purchases/orders')->assertForbidden();
        $this->post('/purchases/receipts', [])->assertForbidden();
    }
}
