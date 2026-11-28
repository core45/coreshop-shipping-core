<?php

declare(strict_types=1);

namespace Core45\Shipping\Contracts\Capabilities;

use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\Data\ShipmentLabel;

/**
 * Optional capability of a ShippingHandler: one file with the labels of many shipments, for
 * the bulk "Print labels" action on the orders table.
 */
interface ProvidesBulkLabels extends ProvidesLabels
{
    /** Most labels one call may request (ShipX allows 100 per request). */
    public const int MAX_LABELS = 100;

    /**
     * @param  non-empty-list<Shipment>  $shipments  At most MAX_LABELS, all of this handler, each with hasLabel() true.
     *
     * @throws ShipmentOperationFailed when the carrier refuses
     */
    public function shipmentLabels(array $shipments): ShipmentLabel;
}
