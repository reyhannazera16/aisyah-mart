<?php

namespace Database\Factories;

use App\Models\Business;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            'business_id' => fn () => Business::query()->firstOrCreate(['name' => 'Bisnis Uji'])->id,
            'is_active' => true,
        ];
    }

    /**
     * Pasang role ke user (RbacSeeder harus sudah dijalankan).
     */
    public function role(string ...$roles): static
    {
        return $this->afterCreating(fn (User $user) => $user->roles()->sync(Role::whereIn('name', $roles)->pluck('id')));
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }
}
