<?php

declare(strict_types=1);

namespace Core45\Shipping\Shipments\Data;

use Carbon\CarbonImmutable;
use Core45\Shipping\Enums\ShipmentStatus;
use DateTimeInterface;

/**
 * One status change reported by the carrier. (shipment, carrierStatus, occurredAt) identifies
 * it: the same event reported twice is recorded once.
 */
final readonly class TrackingEvent
{
    public CarbonImmutable $occurredAt;

    /**
     * @param  string  $carrierStatus  The carrier's raw status name, e.g. 'ready_to_pickup'.
     * @param  DateTimeInterface  $occurredAt  When the carrier says it happened. Normalised to UTC, whole seconds.
     * @param  ShipmentStatus|null  $status  The mapped status; null when the handler does not know this carrier status (kept raw, status unchanged).
     * @param  array<string, mixed>  $payload  The carrier's event data, stored in shipment_events.payload.
     */
    public function __construct(
        public string $carrierStatus,
        DateTimeInterface $occurredAt,
        public ?ShipmentStatus $status = null,
        public array $payload = [],
    ) {
        $this->occurredAt = CarbonImmutable::instance($occurredAt)->utc()->startOfSecond();
    }
}
