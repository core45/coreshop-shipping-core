<?php

declare(strict_types=1);

namespace Core45\Shipping\Contracts\Capabilities;

use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;

/**
 * Optional capability of a ShippingHandler: cancel a shipment at the carrier.
 */
interface CancelsShipments
{
    /**
     * Whether the carrier still accepts a cancellation (ShipX: only in 'created' or
     * 'offers_prepared'). Drives the visibility of the Cancel action.
     */
    public function canCancel(Shipment $shipment): bool;

    /**
     * @return bool true when the carrier cancelled it; false when it refused (too late)
     *
     * @throws ShipmentOperationFailed when the carrier call fails
     */
    public function cancel(Shipment $shipment): bool;
}
