<?php

namespace Tests\Feature;

use App\Domain\Accounting\CashVoucherService;
use App\Domain\Sales\PosSessionService;
use App\Domain\Sales\SaleService;
use App\Models\Business;
use App\Models\BusinessSetting;
use App\Models\CashAccount;
use App\Models\Customer;
use App\Models\ExpenseCategory;
use App\Models\LoyaltyPoint;
use App\Models\PaymentMethod;
use App\Models\PosHeldCart;
use App\Models\PosSession;
use App\Models\PosTerminal;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Fitur kasir setara Bee POS: terminal, antrian, kas shift, riwayat, poin, timbangan, semi-offline, layar pelanggan. */
class PosExtrasTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private Warehouse $wh;

    private CashAccount $laci;

    private CashAccount $brankas;

    private Product $p;

    private PaymentMethod $cash;

    protected function setUp(): void
    {
        parent::setUp();
        config(['business_defaults.proof_required' => false]);
        $admin = $this->userWithRole('admin');
        $this->actingAs($admin);
        $this->wh = Warehouse::create(['code' => 'TK', 'name' => 'Toko', 'is_default' => true]);
        $this->laci = CashAccount::create(['code' => 'LACI', 'name' => 'Laci kasir', 'type' => 'cash']);
        $this->brankas = CashAccount::create(['code' => 'BRK', 'name' => 'Brankas', 'type' => 'cash']);
        $this->cash = PaymentMethod::create(['code' => 'CASH', 'name' => 'Tunai', 'type' => 'cash', 'cash_account_id' => $this->laci->id]);
        PaymentMethod::create(['code' => 'QRIS', 'name' => 'QRIS', 'type' => 'qris', 'cash_account_id' => $this->brankas->id]);
        $this->p = Product::create(['sku' => 'BRS5', 'name' => 'Beras 5kg', 'base_unit_id' => $this->unit()->id, 'selling_price' => 75000]);
        $this->p->units()->create(['unit_id' => $this->p->base_unit_id, 'conversion' => 1, 'is_base' => true, 'barcode' => '8990001']);
        $this->post('/inventory/in', ['source' => 'opening', 'date' => now()->toDateString(), 'warehouse_id' => $this->wh->id, 'post' => true,
            'items' => json_encode([['product_id' => $this->p->id, 'qty' => 10, 'unit_price' => 60000]])])->assertSessionHasNoErrors();
        app(CashVoucherService::class)->create(['type' => 'opening', 'date' => now()->toDateString(), 'cash_account_id' => $this->brankas->id, 'amount' => 1000000, 'description' => 'Modal']);
        $this->cashier = $this->userWithRole('cashier');
    }

    private function setting(string $k, mixed $v): void
    {
        BusinessSetting::updateOrCreate(['business_id' => Business::first()->id, 'key' => $k], ['value' => $v]);
    }

    private function openSession(?int $terminal = null): PosSession
    {
        $this->post('/pos/open', ['warehouse_id' => $this->wh->id, 'cash_account_id' => $this->laci->id, 'opening_cash' => 100000, 'pos_terminal_id' => $terminal])->assertSessionHasNoErrors();

        return PosSession::where('user_id', auth()->id())->where('status', 'open')->firstOrFail();
    }

    private function checkout(array $extra = [], int $qty = 1, int $paid = 100000)
    {
        return $this->postJson('/pos/checkout', $extra + ['items' => [['product_id' => $this->p->id, 'qty' => $qty]],
            'payments' => [['payment_method_id' => $this->cash->id, 'amount' => $paid]]], ['X-Idempotency-Key' => uniqid('k', true)]);
    }

    public function test_terminal_hold_cash_and_history(): void
    {
        $t = PosTerminal::create(['code' => 'KSR-01', 'name' => 'Kasir depan', 'warehouse_id' => $this->wh->id, 'cash_account_id' => $this->laci->id]);
        $this->actingAs($this->cashier);
        $this->get('/pos')->assertOk()->assertInertia(fn ($pg) => $pg->where('terminals.0.label', 'KSR-01 · Kasir depan')->where('terminals.0.busy', false));
        $s = $this->openSession($t->id);
        $this->assertSame($t->id, $s->pos_terminal_id);
        // terminal yang sedang dipakai tidak bisa dibuka kasir lain
        $this->actingAs($this->userWithRole('cashier'))->post('/pos/open', ['warehouse_id' => $this->wh->id, 'cash_account_id' => $this->laci->id, 'opening_cash' => 0, 'pos_terminal_id' => $t->id])
            ->assertSessionHas('error');
        $this->actingAs($this->cashier);

        // tunda & panggil kembali
        $this->postJson('/pos/held', ['label' => 'Bu Ani', 'total' => 75000, 'cart' => ['lines' => [['product_id' => $this->p->id, 'qty' => 1, 'name' => 'Beras']], 'discount' => '']])
            ->assertOk()->assertJsonPath('label', 'Bu Ani');
        $held = PosHeldCart::firstOrFail();
        $this->getJson('/pos/held')->assertJsonPath('0.items', 1);
        $this->postJson("/pos/held/{$held->id}/recall")->assertJsonPath('lines.0.product_id', $this->p->id);
        $this->assertSame(0, PosHeldCart::count());

        // penjualan tunai lalu kas keluar (biaya) & kas masuk (tambah kembalian)
        $this->checkout()->assertOk();
        $this->postJson('/pos/cash', ['kind' => 'expense', 'amount' => 20000, 'description' => 'Beli galon', 'expense_category_id' => ExpenseCategory::first()->id], ['X-Idempotency-Key' => 'c1'])->assertOk();
        $this->postJson('/pos/cash', ['kind' => 'topup', 'amount' => 50000, 'description' => 'Uang receh', 'other_account_id' => $this->brankas->id], ['X-Idempotency-Key' => 'c2'])->assertOk();
        $this->postJson('/pos/cash', ['kind' => 'deposit', 'amount' => 999999999, 'description' => 'Setor', 'other_account_id' => $this->brankas->id], ['X-Idempotency-Key' => 'c3'])
            ->assertStatus(422); // melebihi uang di laci
        $summary = app(PosSessionService::class)->summary($s->fresh());
        $this->assertSame('50000.00', $summary['cash_in']);
        $this->assertSame('20000.00', $summary['cash_out']);
        $this->assertSame('205000.00', $summary['expected_cash']); // 100.000 + 75.000 + 50.000 − 20.000
        $this->getJson('/pos/cash')->assertJsonCount(2, 'movements');

        // riwayat & cetak ulang
        $this->getJson('/pos/transactions')->assertJsonPath('0.total', '75000.00')->assertJsonPath('0.offline', false);
        $url = $this->getJson('/pos/transactions')->json('0.print_url');
        $this->assertStringContainsString('reprint=1', $url);
        $this->get(parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY))->assertOk()->assertSee('CETAK ULANG');
        $this->get('/pos/display')->assertOk()->assertInertia(fn ($pg) => $pg->component('sales/customer-display'));
    }

    public function test_loyalty_points_earn_redeem_and_void(): void
    {
        foreach (['loyalty_enabled' => true, 'loyalty_earn_per' => 10000, 'loyalty_point_value' => 100] as $k => $v) {
            $this->setting($k, $v);
        }
        $member = Customer::create(['code' => 'M1', 'name' => 'Member Setia']);
        $this->actingAs($this->cashier);
        $this->openSession();
        $this->checkout(['customer_id' => $member->id], 2, 150000)->assertOk()->assertJsonPath('points_earned', 15);
        $this->assertSame(15, $member->fresh()->points);

        // pakai 10 poin = Rp1.000 potongan (kasir tanpa izin diskon tetap boleh)
        $this->postJson('/pos/quote', ['customer_id' => $member->id, 'points_redeem' => 10, 'items' => [['product_id' => $this->p->id, 'qty' => 1]]])
            ->assertJsonPath('total', '74000.00');
        $res = $this->checkout(['customer_id' => $member->id, 'points_redeem' => 10], 1, 74000)->assertOk();
        $sale = Sale::where('number', $res->json('number'))->firstOrFail();
        $this->assertSame(10, $sale->points_redeemed);
        $this->assertSame('1000.00', $sale->points_value);
        $this->assertSame(15 - 10 + 7, $member->fresh()->points); // 74.000 → 7 poin
        $this->checkout(['customer_id' => $member->id, 'points_redeem' => 999], 1)->assertStatus(422);

        // batal → poin dipakai kembali, poin didapat ditarik
        $this->actingAs($this->userWithRole('admin'));
        app(SaleService::class)->void($sale, 'salah input');
        $this->assertSame(15, $member->fresh()->points);
        $this->assertSame(4, LoyaltyPoint::count()); // earn, redeem, earn, reverse
        $this->get("/sales/{$sale->id}/print?paper=80mm")->assertOk()->assertSee('Poin (10)');
    }

    public function test_scale_barcode_lookup(): void
    {
        $this->setting('scale_barcode_enabled', true);
        $kg = $this->unit('KG');
        $daging = Product::create(['sku' => '01234', 'name' => 'Daging sapi', 'base_unit_id' => $kg->id, 'selling_price' => 120000]);
        $daging->units()->create(['unit_id' => $kg->id, 'conversion' => 1, 'is_base' => true]);
        // 20 | 01234 | 01250 (1.250 gram) | check digit
        $this->getJson('/products/lookup?q=2001234012508')->assertJsonPath('0.id', $daging->id)->assertJsonPath('0.exact', true)->assertJsonPath('0.scale_qty', '1.250');
        $this->setting('scale_barcode_mode', 'price');
        // harga Rp60.000 → 0,5 kg
        $this->getJson('/products/lookup?q=2001234600009')->assertJsonPath('0.scale_qty', '0.500');
    }

    public function test_semi_offline_catalog_and_sync(): void
    {
        $this->actingAs($this->cashier);
        $s = $this->openSession();
        $cat = $this->getJson('/pos/catalog')->assertOk();
        $row = collect($cat->json('products'))->firstWhere('id', $this->p->id);
        $this->assertSame('75000.00', $row['units'][0]['price']);
        $this->assertSame('8990001', $row['units'][0]['barcode']);

        $payload = ['offline_id' => '6f1c2b1e-1111-4a2b-9c3d-000000000001', 'offline_at' => now()->utc()->subMinutes(30)->toIso8601String(), 'pos_session_id' => $s->id,
            'total' => 1500000, 'items' => [['product_id' => $this->p->id, 'unit_id' => $this->p->base_unit_id, 'qty' => 20, 'unit_price' => 75000]],
            'payments' => [['payment_method_id' => $this->cash->id, 'amount' => 1500000]]];
        // stok hanya 10 tapi barang sudah keluar fisik saat offline → tetap tercatat (stok minus)
        $first = $this->postJson('/pos/offline-sync', $payload);
        $first->assertOk();
        $sale = Sale::where('offline_id', $payload['offline_id'])->firstOrFail();
        $this->assertNotNull($sale->offline_at);
        $this->assertSame(now()->subMinutes(30)->format('Y-m-d H:i'), $sale->date->format('Y-m-d H:i'), 'jam transaksi offline mengikuti zona waktu toko');
        $this->assertSame('1500000.00', $sale->total);
        $this->assertSame('-10.0000', $this->p->fresh()->stock_qty);
        // dikirim ulang (koneksi putus saat menunggu jawaban) → tidak dobel
        $this->postJson('/pos/offline-sync', $payload)->assertOk()->assertJsonPath('number', $first->json('number'))->assertJsonPath('duplicate', true);
        $this->assertSame(1, Sale::where('offline_id', $payload['offline_id'])->count());
        $this->assertSame('1600000.00', (string) app(PosSessionService::class)->expectedCash($s->fresh()));

        // sesi sudah ditutup → transaksi offline tertinggal tetap bisa masuk ke sesinya
        $this->post("/pos/sessions/{$s->id}/close", ['counted_cash' => 1600000])->assertRedirect();
        $late = array_merge($payload, ['offline_id' => '6f1c2b1e-1111-4a2b-9c3d-000000000002', 'total' => 75000, 'items' => [['product_id' => $this->p->id, 'unit_id' => $this->p->base_unit_id, 'qty' => 1, 'unit_price' => 75000]],
            'payments' => [['payment_method_id' => $this->cash->id, 'amount' => 75000]]]);
        $this->postJson('/pos/offline-sync', $late)->assertOk();
        // tempo tidak boleh dari offline; sesi milik kasir lain ditolak
        $credit = PaymentMethod::create(['code' => 'TEMPO', 'name' => 'Tempo', 'type' => 'credit']);
        $this->postJson('/pos/offline-sync', array_merge($late, ['offline_id' => 'x-3', 'payments' => [['payment_method_id' => $credit->id, 'amount' => 75000]]]))->assertStatus(422);
        $this->actingAs($this->userWithRole('cashier'))->postJson('/pos/offline-sync', array_merge($late, ['offline_id' => 'x-4']))->assertNotFound();
    }
}
