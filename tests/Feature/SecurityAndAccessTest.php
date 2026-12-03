<?php

namespace Tests\Feature;

use App\Domain\Auth\TwoFactor;
use App\Domain\Support\CurrentBusiness;
use App\Models\AuditLog;
use App\Models\Business;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class SecurityAndAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_registration_is_disabled(): void
    {
        $this->get('/register')->assertNotFound();
        $this->post('/register', ['name' => 'x', 'email' => 'x@x.com', 'password' => 'password1', 'password_confirmation' => 'password1'])->assertNotFound();
    }

    public function test_failed_and_successful_logins_are_audited(): void
    {
        $user = $this->userWithRole('cashier');

        $this->post('/login', ['email' => $user->email, 'password' => 'salah'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertDatabaseHas('audit_logs', ['event' => 'login_failed', 'auditable_id' => $user->id]);

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/pos'); // kasir langsung ke layar kasir
        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('audit_logs', ['event' => 'login', 'user_id' => $user->id]);
    }

    public function test_inactive_user_cannot_login(): void
    {
        $user = User::factory()->role('cashier')->create(['is_active' => false]);

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_login_is_rate_limited_after_five_failures(): void
    {
        $user = $this->userWithRole('cashier');
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => $user->email, 'password' => 'salah']);
        }

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_two_factor_is_required_when_enabled(): void
    {
        $secret = TwoFactor::generateSecret();
        $user = $this->userWithRole('admin');
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect(route('two-factor.challenge'));
        $this->assertGuest();

        $this->post('/two-factor-challenge', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->assertGuest();

        $this->post('/two-factor-challenge', ['code' => (new Google2FA)->getCurrentOtp($secret)])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
    }

    public function test_cashier_cannot_access_admin_or_create_products(): void
    {
        $cashier = $this->userWithRole('cashier');
        $this->actingAs($cashier);

        $this->get('/admin/users')->assertForbidden();
        $this->get('/admin/audit-logs')->assertForbidden();
        $this->get('/admin/settings')->assertForbidden();
        $this->get('/products/create')->assertForbidden();
        $this->post('/products', [])->assertForbidden();
        $this->post('/master/units', ['code' => 'X', 'name' => 'X'])->assertForbidden();
        $this->get('/products')->assertOk(); // boleh melihat produk
    }

    public function test_cost_is_hidden_from_cashier(): void
    {
        $cashier = $this->userWithRole('cashier');
        $unit = $this->unit();
        $product = CurrentBusiness::runAs($cashier->business_id, fn () => Product::create(['sku' => 'A1', 'name' => 'Produk A', 'base_unit_id' => $unit->id, 'selling_price' => 5000, 'last_purchase_price' => 3000]));

        $this->actingAs($cashier)->get("/products/{$product->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('product.current_cost', null)->where('product.last_purchase_price', null));
    }

    public function test_data_from_another_business_is_not_accessible(): void
    {
        $other = Business::create(['name' => 'Bisnis Lain']);
        $otherUnit = $this->unit('PCS', $other->id);
        $foreignProduct = CurrentBusiness::runAs($other->id, fn () => Product::create(['sku' => 'X1', 'name' => 'Rahasia', 'base_unit_id' => $otherUnit->id, 'selling_price' => 1]));
        $foreignSupplier = CurrentBusiness::runAs($other->id, fn () => Supplier::create(['code' => 'S1', 'name' => 'Supplier Lain']));

        $admin = $this->userWithRole('admin');
        $this->actingAs($admin);

        $this->get("/products/{$foreignProduct->id}")->assertNotFound();
        $this->put("/partners/suppliers/{$foreignSupplier->id}", ['name' => 'Hack', 'term_type' => 'cash'])->assertNotFound();
        $this->delete("/partners/suppliers/{$foreignSupplier->id}")->assertNotFound();
        $this->get('/products?q=Rahasia')->assertInertia(fn ($page) => $page->where('products.total', 0));
        $this->assertDatabaseHas('suppliers', ['id' => $foreignSupplier->id, 'name' => 'Supplier Lain']);
    }

    public function test_manager_cannot_grant_admin_role(): void
    {
        $manager = User::factory()->role('manager')->create();
        $manager->roles()->first()->permissions()->attach(Permission::where('name', 'user.manage')->value('id'));
        $adminRoleId = Role::where('name', 'admin')->value('id');

        $this->actingAs($manager)->post('/admin/users', [
            'name' => 'Penyusup', 'email' => 'p@x.com', 'password' => 'password123', 'password_confirmation' => 'password123', 'roles' => [$adminRoleId],
        ])->assertSessionHasErrors('roles.0');
        $this->assertDatabaseMissing('users', ['email' => 'p@x.com']);
    }

    public function test_audit_logs_cannot_be_modified(): void
    {
        $user = $this->userWithRole('admin');
        $log = AuditLog::withoutGlobalScopes()->create(['event' => 'test', 'user_id' => $user->id, 'business_id' => $user->business_id]);

        $log->description = 'diubah';
        $this->assertFalse($log->save());
        $this->assertFalse($log->delete());
        $this->assertDatabaseHas('audit_logs', ['id' => $log->id, 'description' => null]);
    }

    public function test_security_headers_are_sent(): void
    {
        $this->get('/login')->assertHeader('X-Frame-Options', 'SAMEORIGIN')->assertHeader('X-Content-Type-Options', 'nosniff');
    }
}
