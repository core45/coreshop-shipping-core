<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Shipping;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test fixture: mirrors the Coreshop host's ShippingFactory for the columns the package tests use.
 *
 * @extends Factory<Shipping>
 */
class ShippingFactory extends Factory
{
    protected $model = Shipping::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'active' => true,
            'price' => fake()->numberBetween(500, 3000),
            'tax' => 23,
            'shipping_separate' => false,
            'notes' => null,
            'free_shipping_active' => false,
            'free_shipping_from' => 0,
            'calculate_weight_coefficient' => false,
            'bulk_capacity' => 0,
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (Shipping $shipping): void {
            $name = fake()->randomElement(['Standard Delivery', 'Express Delivery', 'Courier', 'Paczkomat', 'Post Office']);

            foreach ((array) config('translatable.locales', ['en']) as $locale) {
                $shipping->translateOrNew($locale)->name = $name;
                $shipping->translateOrNew($locale)->description = fake()->sentence();
            }

            $shipping->save();
        });
    }

    public function withName(string $name): static
    {
        return $this->afterCreating(function (Shipping $shipping) use ($name): void {
            foreach ((array) config('translatable.locales', ['en']) as $locale) {
                $shipping->translateOrNew($locale)->name = $name;
            }

            $shipping->save();
        });
    }

    /**
     * Binds the row to a Core45\Shipping handler key, e.g. 'inpost_locker'.
     */
    public function withHandler(string $handler): static
    {
        return $this->state(fn (array $attributes): array => [
            'handler' => $handler,
        ]);
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes): array => [
            'active' => false,
        ]);
    }
}
