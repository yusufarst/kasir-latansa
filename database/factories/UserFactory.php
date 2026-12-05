<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Synthetic users only (docs/06 §2).
 *
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    protected static ?string $password;

    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'username' => Str::lower(fake()->unique()->bothify('user.####??')),
            'password' => static::$password ??= Hash::make('password'),
            'role' => 'cashier',
            'is_active' => true,
            'must_change_password' => false,
        ];
    }

    public function owner(): static
    {
        return $this->state(['role' => 'owner']);
    }

    public function admin(): static
    {
        return $this->state(['role' => 'admin']);
    }

    public function cashier(): static
    {
        return $this->state(['role' => 'cashier']);
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }

    public function mustChangePassword(): static
    {
        return $this->state(['must_change_password' => true]);
    }
}
