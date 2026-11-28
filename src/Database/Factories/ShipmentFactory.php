<?php

declare(strict_types=1);

namespace Core45\Shipping\Database\Factories;

use App\Models\Order;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\Data\OrderShipmentLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Lives under src/ so the package's existing Core45\Shipping\ autoload mapping covers it.
 *
 * @extends Factory<Shipment>
 */
final class ShipmentFactory extends Factory
{
    protected $model = Shipment::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'handler' => 'fake_shipments',
            'line_key' => OrderShipmentLine::BULK,
            'external_id' => (string) fake()->unique()->numberBetween(100000, 999999),
            'tracking_number' => null,
            'status' => ShipmentStatus::Created,
            'currency' => 'PLN',
            'reference' => fake()->bothify('######-???'),
            'target_point_code' => 'WAW01M',
            'is_return' => false,
            'meta' => [],
        ];
    }

    public function confirmed(): self
    {
        return $this->state(fn (): array => [
            'status' => ShipmentStatus::Confirmed,
            'tracking_number' => fake()->numerify('6########################'),
            'confirmed_at' => now(),
        ]);
    }

    public function delivered(): self
    {
        return $this->confirmed()->state(fn (): array => [
            'status' => ShipmentStatus::Delivered,
            'delivered_at' => now(),
        ]);
    }

    public function failed(string $error = 'Rejected by the carrier'): self
    {
        return $this->state(fn (): array => [
            'status' => ShipmentStatus::Failed,
            'external_id' => null,
            'error' => $error,
        ]);
    }

    public function cancelled(): self
    {
        return $this->state(fn (): array => ['status' => ShipmentStatus::Cancelled]);
    }

    public function asReturn(): self
    {
        return $this->state(fn (): array => ['is_return' => true]);
    }

    public function forLine(string $lineKey): self
    {
        return $this->state(fn (): array => ['line_key' => $lineKey]);
    }
}
