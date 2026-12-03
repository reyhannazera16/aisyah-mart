<?php

namespace Tests\Feature;

use App\Domain\Payments\Qris;
use App\Domain\Purchasing\PurchasingService;
use App\Domain\Sales\PosSessionService;
use App\Models\CashAccount;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\RealtimeEvent;
use App\Models\Supplier;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Transaksi realtime antar perangkat, QRIS dinamis dari QRIS statis toko, struk teks untuk printer USB. */
class RealtimeQrisTest extends TestCase
{
    use RefreshDatabase;

    private function tlv(string $tag, string $value): string
    {
        return $tag.str_pad((string) strlen($value), 2, '0', STR_PAD_LEFT).$value;
    }

    /** QRIS statis contoh yang sah (CRC dihitung). */
    private function staticQris(string $merchant = 'Aisyah Mart'): string
    {
        $m26 = $this->tlv('00', 'ID.DANA.WWW').$this->tlv('01', '936009153022591481').$this->tlv('02', '022591481').$this->tlv('03', 'UMI');
        $m51 = $this->tlv('00', 'ID.CO.QRIS.WWW').$this->tlv('02', 'ID1021104959254').$this->tlv('03', 'UMI');
        $body = $this->tlv('00', '01').$this->tlv('01', '11').$this->tlv('26', $m26).$this->tlv('51', $m51).$this->tlv('52', '8999')
            .$this->tlv('53', '360').$this->tlv('58', 'ID').$this->tlv('59', $merchant).$this->tlv('60', 'Bandung').$this->tlv('61', '40111').'6304';

        return $body.Qris::crc16($body);
    }

    private function setupStore(): array
    {
        $wh = Warehouse::create(['code' => 'TK', 'name' => 'Toko', 'is_default' => true]);
        $laci = CashAccount::create(['code' => 'LACI', 'name' => 'Laci', 'type' => 'cash']);
        $cash = PaymentMethod::create(['code' => 'CASH', 'name' => 'Tunai', 'type' => 'cash', 'cash_account_id' => $laci->id]);
        $p = Product::create(['sku' => 'A', 'name' => 'Aqua 600ml', 'base_unit_id' => $this->unit()->id, 'selling_price' => 4000]);
        $p->units()->create(['unit_id' => $p->base_unit_id, 'conversion' => 1, 'is_base' => true]);
        app(PurchasingService::class)->receive(['supplier_id' => Supplier::create(['code' => 'S', 'name' => 'S'])->id, 'warehouse_id' => $wh->id,
            'date' => now()->toDateString(), 'items' => [['product_id' => $p->id, 'qty' => 50, 'unit_price' => 2500]]]);

        return [$wh, $laci, $cash, $p];
    }

    public function test_transaction_on_android_appears_for_other_devices(): void
    {
        $cashier = $this->userWithRole('cashier');
        $this->actingAs($cashier);
        [$wh, $laci, $cash, $p] = $this->setupStore();
        $session = app(PosSessionService::class)->open($wh->id, $laci->id, '100000');

        // layar desktop: ambil posisi awal
        $cursor = $this->getJson('/realtime')->assertOk()->json('cursor');
        $this->assertIsInt($cursor);
        $this->getJson("/realtime?after={$cursor}")->assertOk()->assertJsonCount(0, 'events');

        // transaksi dari aplikasi Android (akun yang sama)
        $this->withHeader('User-Agent', 'Mozilla/5.0 (Linux; Android 14) AisyahMartAndroid/1.2.0')
            ->postJson('/pos/checkout', ['items' => [['product_id' => $p->id, 'qty' => 2]], 'payments' => [['payment_method_id' => $cash->id, 'amount' => 8000]]],
                ['Idempotency-Key' => (string) Str::uuid()])->assertOk();

        $events = $this->getJson("/realtime?after={$cursor}")->assertOk()->json('events');
        $sale = collect($events)->firstWhere('type', 'sale.created');
        $this->assertNotNull($sale, 'Transaksi baru harus terkirim ke layar lain');
        $this->assertSame('android', $sale['payload']['device']);
        $this->assertSame($session->id, $sale['payload']['session_id']);
        $this->assertSame('8000.00', $sale['payload']['total']);
        $this->assertTrue($sale['mine']);
        $this->assertNotNull(collect($events)->firstWhere('type', 'stock.changed'), 'Perubahan stok ikut terkirim');

        // kasir lain tidak melihat transaksi kasir ini, hanya perubahan stok
        $other = $this->userWithRole('cashier');
        $types = collect($this->actingAs($other)->getJson("/realtime?after={$cursor}")->json('events'))->pluck('type')->unique()->values()->all();
        $this->assertSame(['stock.changed'], $types);
        // pengawas melihat semua
        $sup = $this->userWithRole('cashier_supervisor');
        $this->assertContains('sale.created', collect($this->actingAs($sup)->getJson("/realtime?after={$cursor}")->json('events'))->pluck('type')->all());

        // tutup kasir juga terkirim
        $this->actingAs($cashier);
        app(PosSessionService::class)->close($session, '108000', null);
        $this->assertTrue(RealtimeEvent::where('type', 'session.closed')->where('subject_id', $session->id)->exists());
    }

    public function test_qris_static_to_dynamic_with_amount(): void
    {
        $static = $this->staticQris();
        $info = Qris::inspect($static);
        $this->assertSame('Aisyah Mart', $info['merchant']);
        $this->assertSame('ID1021104959254', $info['nmid']);
        $this->assertFalse($info['dynamic']);

        $dynamic = Qris::withAmount($static, 83000);
        $this->assertStringContainsString('010212', $dynamic, 'Tag 01 menjadi 12 (dinamis)');
        $this->assertStringContainsString('540583000', $dynamic, 'Nominal Rp83.000 disisipkan');
        $this->assertTrue(Qris::inspect($dynamic)['dynamic']);
        $this->assertSame('29B1', Qris::crc16('123456789'), 'CRC16-CCITT standar');

        // QRIS rusak ditolak
        $this->expectException(\InvalidArgumentException::class);
        Qris::inspect(substr($static, 0, -4).'0000');
    }

    public function test_admin_sets_qris_and_cashier_gets_amount_qr(): void
    {
        $admin = $this->userWithRole('admin');
        $this->actingAs($admin)->post('/admin/settings/qris', ['payload' => 'bukan qris'])->assertSessionHasErrors('payload');
        $this->post('/admin/settings/qris', ['payload' => Qris::withAmount($this->staticQris(), 5000)])->assertSessionHasErrors('payload');
        $this->post('/admin/settings/qris', ['payload' => $this->staticQris()])->assertSessionHas('success');
        $this->get('/admin/settings')->assertInertia(fn ($p) => $p->where('qris.merchant', 'Aisyah Mart'));
        $this->get('/pos/qris-preview')->assertOk()->assertHeader('Content-Type', 'image/svg+xml');

        $cashier = $this->userWithRole('cashier');
        $res = $this->actingAs($cashier)->getJson('/pos/qris?amount=83000')->assertOk()->json();
        $this->assertSame(83000, $res['amount']);
        $this->assertStringContainsString('<svg', $res['svg']);
        $this->assertTrue(Qris::inspect($res['payload'])['dynamic']);
        $this->getJson('/pos/qris?amount=0')->assertStatus(422);
        $this->actingAs($cashier)->post('/admin/settings/qris', ['payload' => $this->staticQris()])->assertForbidden();

        $this->actingAs($admin)->delete('/admin/settings/qris')->assertSessionHas('success');
        $this->actingAs($cashier)->getJson('/pos/qris?amount=1000')->assertNotFound()->assertJsonPath('configured', false);
    }

    public function test_receipt_text_for_usb_printer(): void
    {
        $cashier = $this->userWithRole('cashier');
        $this->actingAs($cashier);
        [$wh, $laci, $cash, $p] = $this->setupStore();
        app(PosSessionService::class)->open($wh->id, $laci->id, '0');
        $id = $this->postJson('/pos/checkout', ['items' => [['product_id' => $p->id, 'qty' => 3]], 'payments' => [['payment_method_id' => $cash->id, 'amount' => 20000]]],
            ['Idempotency-Key' => (string) Str::uuid()])->json('id');

        $lines = $this->getJson("/sales/{$id}/receipt-text?width=32")->assertOk()->json('lines');
        $text = collect($lines)->pluck('t')->implode("\n");
        $this->assertStringContainsString('Aqua 600ml', $text);
        $this->assertStringContainsString('12.000', $text);
        $this->assertStringContainsString('Kembali', $text);
        foreach ($lines as $l) {
            $this->assertLessThanOrEqual(32, mb_strlen($l['t']), "Baris terlalu lebar: {$l['t']}");
        }
        $this->assertTrue(collect($lines)->contains(fn ($l) => str_starts_with($l['t'], 'TOTAL') && $l['b']));
    }
}
