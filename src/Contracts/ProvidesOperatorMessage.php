<?php

declare(strict_types=1);

namespace Core45\Shipping\Contracts;

/**
 * Implemented by an exception a CreatesShipments handler throws when the outcome of its create
 * call is unknown (not a ShipmentOperationFailed): ShipmentService stores operatorMessage() as
 * the row's error instead of its generic "outcome unknown" text, so a carrier that resolves a
 * lost call its own way can tell the admin how. The message is shown to the admin as is: it is
 * translated and never carries credentials or request data.
 */
interface ProvidesOperatorMessage
{
    public function operatorMessage(): string;
}
