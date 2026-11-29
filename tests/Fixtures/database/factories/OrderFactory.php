<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Order;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test fixture: mirrors the Coreshop host's OrderFactory for the columns the package tests use.
 *
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
{
    protected $model = Order::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'paid' => fake()->boolean(70),
            'total' => fake()->numberBetween(10, 100000),
            'payment_method_id' => 2,
            'status_id' => 1,
            'first_name' => fake()->firstName(),
            'family_name' => fake()->lastName(),
            'contact_email' => fake()->email(),
            'is_company' => fake()->boolean(20),
            'company_name' => fake()->company(),
            'street' => fake()->streetAddress(),
            'city' => fake()->city(),
            'postal_code' => fake()->postcode(),
            'phone' => fake()->phoneNumber(),
            'locale' => null,
            'data' => [
                'customer_email' => fake()->email(),
                'customer_name' => fake()->name(),
            ],
        ];
    }
}
