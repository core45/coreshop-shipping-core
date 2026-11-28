<?php

declare(strict_types=1);

namespace Core45\Shipping\Events;

use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\Models\Shipment;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A shipment's mapped status really changed (a repeated or unknown carrier status never fires
 * it). Dispatched after the surrounding transaction commits.
 */
final readonly class ShipmentStatusChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public Shipment $shipment,
        public ShipmentStatus $from,
        public ShipmentStatus $to,
    ) {}
}
