<?php

declare(strict_types=1);

namespace Core45\Shipping\Contracts\Capabilities;

use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\Data\ShipmentLabel;

/**
 * Optional capability of a ShippingHandler: fetch the label of one shipment. Labels are
 * streamed to the admin through an authenticated route and never stored.
 */
interface ProvidesLabels
{
    /**
     * Whether a label can be fetched for this shipment now (ShipX: only from 'confirmed').
     * Drives the visibility of the Download label action.
     */
    public function hasLabel(Shipment $shipment): bool;

    /**
     * Named shipmentLabel(), not label(): ShippingHandler::label() is the handler's display name.
     *
     * @throws ShipmentOperationFailed when the carrier has no label for it
     */
    public function shipmentLabel(Shipment $shipment): ShipmentLabel;
}
