<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Synthetic stationery products (docs/06 §2).
 *
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    protected $model = Product::class;

    public function definition(): array
    {
        return [
            'code' => 'T'.fake()->unique()->numerify('######'),
            'name' => 'Barang uji '.fake()->unique()->numberBetween(1, 999999),
            'unit_id' => fn () => Unit::query()->where('code', 'pcs')->value('id') ?? Unit::query()->create(['code' => 'pcs', 'name' => 'Pcs'])->id,
            'price' => 5000,
            'created_by' => fn () => User::query()->value('id') ?? User::factory()->create()->id,
        ];
    }
}
