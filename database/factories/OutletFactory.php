<?php

namespace Database\Factories;

use App\Models\Outlet;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Synthetic outlets (docs/06 §2).
 *
 * @extends Factory<Outlet>
 */
class OutletFactory extends Factory
{
    protected $model = Outlet::class;

    public function definition(): array
    {
        return [
            'code' => strtoupper(fake()->unique()->bothify('T###')),
            'name' => 'Outlet '.fake()->city(),
            'allow_negative_stock' => false,
            'is_active' => true,
        ];
    }
}
