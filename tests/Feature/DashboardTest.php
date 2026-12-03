<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_the_login_page()
    {
        $this->get('/dashboard')->assertRedirect('/login');
    }

    public function test_authenticated_users_can_visit_the_dashboard()
    {
        $this->actingAs($user = User::factory()->role('manager')->create());

        $this->get('/dashboard')->assertOk();

        // kasir tidak memakai dashboard back office: diarahkan ke layar kasir
        $this->actingAs(User::factory()->role('cashier')->create());
        $this->get('/dashboard')->assertRedirect('/pos');
    }
}
