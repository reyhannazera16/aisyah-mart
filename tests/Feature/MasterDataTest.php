<?php

namespace Tests\Feature;

use App\Domain\Support\CurrentBusiness;
use App\Models\Customer;
use App\Models\PriceLevel;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MasterDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_create_product_with_units_prices_and_variants(): void
    {
        $admin = $this->userWithRole('admin');
        $pcs = $this->unit('PCS');
        $dus = $this->unit('DUS');
        $level = CurrentBusiness::runAs($admin->business_id, fn () => PriceLevel::create(['code' => 'GROSIR', 'name' => 'Grosir']));

        $this->actingAs($admin)->post('/products', [
            'sku' => 'tb-350', 'name' => 'Teh Botol 350ml', 'type' => 'goods', 'base_unit_id' => $pcs->id,
            'selling_price' => 5000, 'last_purchase_price' => 3500, 'min_stock' => 10,
            'units' => json_encode([
                ['unit_id' => $pcs->id, 'conversion' => 1, 'barcode' => '8991001', 'selling_price' => 5000],
                ['unit_id' => $dus->id, 'conversion' => 24, 'barcode' => '8991002', 'selling_price' => 110000, 'is_default_purchase' => true],
            ]),
            'prices' => json_encode([['unit_id' => $pcs->id, 'price_level_id' => $level->id, 'min_qty' => 12, 'price' => 4600, 'discount' => 0]]),
            'variants' => json_encode([['variant_name' => 'Less Sugar', 'sku' => 'TB-350-LS', 'barcode' => '8991003', 'selling_price' => 5500]]),
        ])->assertRedirect();

        $product = Product::where('sku', 'TB-350')->firstOrFail();
        $this->assertSame('0.0000', $product->current_cost, 'HPP tidak boleh diisi dari form');
        $this->assertCount(2, $product->units);
        $this->assertEquals(24, $product->units->firstWhere('unit_id', $dus->id)->conversion);
        $this->assertTrue($product->units->firstWhere('unit_id', $dus->id)->is_default_purchase);
        $this->assertCount(1, $product->prices);
        $this->assertTrue($product->has_variants);
        $this->assertDatabaseHas('products', ['sku' => 'TB-350-LS', 'parent_id' => $product->id]);
        $this->assertDatabaseHas('product_price_histories', ['product_id' => $product->id, 'type' => 'selling']);
        $this->assertDatabaseHas('audit_logs', ['event' => 'created', 'auditable_id' => $product->id]);

        // produk induk ber-varian tidak dijual langsung; scan barcode varian mengarah ke varian
        $this->getJson('/products/lookup?q=8991003')->assertOk()->assertJsonPath('0.sku', 'TB-350-LS')->assertJsonPath('0.exact', true);
    }

    public function test_barcode_must_be_unique_and_current_cost_cannot_be_mass_assigned(): void
    {
        $admin = $this->userWithRole('admin');
        $pcs = $this->unit();
        $this->actingAs($admin);

        $base = ['type' => 'goods', 'base_unit_id' => $pcs->id, 'selling_price' => 1000];
        $this->post('/products', $base + ['sku' => 'A', 'name' => 'A', 'units' => json_encode([['unit_id' => $pcs->id, 'conversion' => 1, 'barcode' => '111']])])->assertRedirect();
        $this->post('/products', $base + ['sku' => 'B', 'name' => 'B', 'units' => json_encode([['unit_id' => $pcs->id, 'conversion' => 1, 'barcode' => '111']])])
            ->assertSessionHasErrors('units');

        $this->post('/products', $base + ['sku' => 'C', 'name' => 'C', 'current_cost' => 999]);
        $this->assertSame('0.0000', Product::where('sku', 'C')->value('current_cost'));
    }

    public function test_selling_price_change_is_recorded_and_requires_permission(): void
    {
        $admin = $this->userWithRole('admin');
        $pcs = $this->unit();
        $product = CurrentBusiness::runAs($admin->business_id, fn () => Product::create(['sku' => 'P1', 'name' => 'P1', 'base_unit_id' => $pcs->id, 'selling_price' => 1000]));

        $payload = ['sku' => 'P1', 'name' => 'P1', 'type' => 'goods', 'base_unit_id' => $pcs->id, 'selling_price' => 1500];
        $this->actingAs($admin)->post("/products/{$product->id}", $payload)->assertRedirect();
        $this->assertEquals(1500, $product->fresh()->selling_price);
        $this->assertDatabaseHas('product_price_histories', ['product_id' => $product->id, 'old_price' => 1000, 'new_price' => 1500]);

        // staff inventory boleh ubah produk, tapi tidak boleh ubah harga jual
        $staff = $this->userWithRole('inventory_staff');
        $this->actingAs($staff)->post("/products/{$product->id}", array_merge($payload, ['selling_price' => 1]))->assertRedirect();
        $this->assertEquals(1500, $product->fresh()->selling_price);
    }

    public function test_simple_master_crud_and_delete_guard(): void
    {
        $admin = $this->userWithRole('admin');
        $this->actingAs($admin);

        $this->post('/master/categories', ['name' => 'Minuman'])->assertSessionHasNoErrors();
        $this->post('/master/categories', ['name' => 'Minuman'])->assertSessionHasErrors('name');
        $cat = ProductCategory::where('name', 'Minuman')->firstOrFail();

        $this->post('/master/units', ['code' => 'box', 'name' => 'Box'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('units', ['code' => 'BOX']);

        $pcs = $this->unit();
        Product::create(['sku' => 'Z', 'name' => 'Z', 'base_unit_id' => $pcs->id, 'selling_price' => 1, 'category_id' => $cat->id]);
        $this->delete("/master/categories/{$cat->id}")->assertSessionHas('error');
        $this->assertNotSoftDeleted($cat);
    }

    public function test_supplier_and_customer_with_auto_code(): void
    {
        $admin = $this->userWithRole('admin');
        $this->actingAs($admin);

        $this->post('/partners/suppliers', ['name' => 'PT Sumber', 'term_type' => 'credit', 'term_days' => 30, 'phone' => '0812-111'])->assertSessionHasNoErrors();
        $s = Supplier::firstOrFail();
        $this->assertStringStartsWith('SUP', $s->code);
        $this->assertSame(30, $s->term_days);

        $this->post('/partners/customers', ['name' => 'Bu Ani', 'term_type' => 'cash', 'term_days' => 99])->assertSessionHasNoErrors();
        $this->assertSame(0, Customer::firstOrFail()->term_days, 'Pelanggan tunai tidak punya tempo');

        $this->post('/partners/customers', ['name' => 'X', 'term_type' => 'cash', 'phone' => 'abc'])->assertSessionHasErrors('phone');
    }

    public function test_costing_method_change_requires_permission_reason_and_password(): void
    {
        $admin = $this->userWithRole('admin'); // admin tidak punya settings.costing
        $this->actingAs($admin)->put('/admin/settings/costing', ['costing_method' => 'fifo', 'reason' => 'kebijakan baru', 'password' => 'password'])->assertForbidden();

        $super = $this->userWithRole('super_admin');
        $this->actingAs($super)->put('/admin/settings/costing', ['costing_method' => 'fifo', 'reason' => 'pendek', 'password' => 'password'])->assertSessionHasErrors('reason');
        $this->actingAs($super)->put('/admin/settings/costing', ['costing_method' => 'fifo', 'reason' => 'Kebijakan akuntansi FIFO', 'password' => 'salah'])->assertSessionHasErrors('password');
        $this->actingAs($super)->put('/admin/settings/costing', ['costing_method' => 'fifo', 'reason' => 'Kebijakan akuntansi FIFO', 'password' => 'password'])->assertSessionHasNoErrors();
        $this->assertSame('fifo', $super->business->fresh()->costing_method);
        $this->assertDatabaseHas('audit_logs', ['event' => 'settings_changed', 'reason' => 'Kebijakan akuntansi FIFO']);
    }

    public function test_negative_stock_setting_requires_admin_permission(): void
    {
        $owner = $this->userWithRole('owner');
        $this->actingAs($owner)->put('/admin/settings', ['settings' => ['allow_negative_stock' => true]])->assertForbidden();
        $this->actingAs($owner)->put('/admin/settings', ['settings' => ['pos_blind_closing' => true]])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('business_settings', ['key' => 'pos_blind_closing']);
    }
}
