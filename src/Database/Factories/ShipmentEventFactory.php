<?php

declare(strict_types=1);

namespace Core45\Shipping\Database\Factories;

use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Models\ShipmentEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ShipmentEvent>
 */
final class ShipmentEventFactory extends Factory
{
    protected $model = ShipmentEvent::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shipment_id' => Shipment::factory(),
            'carrier_status' => 'confirmed',
            'status' => ShipmentStatus::Confirmed,
            'occurred_at' => now()->utc()->startOfSecond(),
            'payload' => [],
        ];
    }

    public function unknown(string $carrierStatus = 'mystery_status'): self
    {
        return $this->state(fn (): array => ['carrier_status' => $carrierStatus, 'status' => null]);
    }
}
