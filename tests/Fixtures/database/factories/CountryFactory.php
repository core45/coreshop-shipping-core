<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Country;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test fixture: mirrors the Coreshop host's CountryFactory for the columns the package tests use.
 *
 * @extends Factory<Country>
 */
class CountryFactory extends Factory
{
    protected $model = Country::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'active' => true,
            'short_code' => fake()->unique()->countryCode(),
            'iso3' => fake()->countryISOAlpha3(),
            'phone_prefix' => fake()->numberBetween(1, 999),
            'name' => fake()->country(),
        ];
    }

    public function poland(): static
    {
        return $this->state(fn (array $attributes): array => [
            'short_code' => 'PL',
            'iso3' => 'POL',
            'phone_prefix' => 48,
            'name' => 'Poland',
        ]);
    }
}
