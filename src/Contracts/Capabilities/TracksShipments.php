<?php

declare(strict_types=1);

namespace Core45\Shipping\Contracts\Capabilities;

use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\Data\TrackingResult;

/**
 * Optional capability of a ShippingHandler: read the shipment's status history from the
 * carrier. Webhook handlers re-fetch through this too, and hand the result to
 * ShipmentService::applyTracking().
 */
interface TracksShipments
{
    /**
     * The carrier's events for this shipment, each with its raw status and the mapped
     * ShipmentStatus (null when unknown). Returning events already recorded is fine:
     * repeats are ignored.
     *
     * @throws ShipmentOperationFailed when the carrier cannot be reached or does not know the shipment
     */
    public function track(Shipment $shipment): TrackingResult;

    /**
     * Public tracking page for the customer, or null when the carrier has none or the
     * shipment has no tracking number yet.
     */
    public function trackingUrl(Shipment $shipment): ?string;
}
