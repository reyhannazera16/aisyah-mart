<?php

namespace Tests;

use App\Domain\Support\CurrentBusiness;
use App\Models\Business;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected bool $seedRbac = true;

    protected function setUp(): void
    {
        parent::setUp();

        if ($this->seedRbac && in_array(RefreshDatabase::class, class_uses_recursive(static::class), true)) {
            $this->seed(RbacSeeder::class);
        }
    }

    protected function userWithRole(string $role, ?Business $business = null): User
    {
        $attrs = $business ? ['business_id' => $business->id] : [];

        return User::factory()->role($role)->create($attrs);
    }

    protected function unit(string $code = 'PCS', ?int $businessId = null): Unit
    {
        $businessId ??= Business::firstOrCreate(['name' => 'Bisnis Uji'])->id;

        return CurrentBusiness::runAs($businessId, fn () => Unit::firstOrCreate(['code' => $code], ['name' => $code]));
    }
}
