<?php

declare(strict_types=1);

namespace Core45\Shipping\Events;

use Core45\Shipping\Models\Shipment;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A carrier accepted a new shipment (or a return). Not fired for a rejected (Failed) attempt.
 * Dispatched after the surrounding transaction commits.
 */
final readonly class ShipmentCreated implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public Shipment $shipment,
    ) {}
}
