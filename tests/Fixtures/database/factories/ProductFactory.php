<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test fixture: mirrors the Coreshop host's ProductFactory for the columns the package tests use.
 *
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    protected $model = Product::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->words(3, true),
            'width_mm' => null,
            'height_mm' => null,
            'depth_mm' => null,
            'unit_weight_g' => null,
        ];
    }
}
