<?php

namespace Database\Factories;

use App\Models\Category;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Synthetic categories (docs/06 §2).
 *
 * @extends Factory<Category>
 */
class CategoryFactory extends Factory
{
    protected $model = Category::class;

    public function definition(): array
    {
        return ['name' => 'Kategori '.fake()->unique()->numberBetween(1, 999999), 'is_active' => true];
    }
}
