<?php

declare(strict_types=1);

namespace Core45\Shipping\Contracts\Capabilities;

use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\Data\ReturnResult;

/**
 * Optional capability of a ShippingHandler: register a customer return for a shipment.
 * The result is stored as a shipments row with is_return = true.
 */
interface CreatesReturns
{
    /**
     * Whether a return can be created for this shipment now. Return false when the shop has
     * no returns agreement with the carrier (e.g. InPost Returns credentials not set, D9), so
     * the Create return action stays hidden.
     */
    public function canCreateReturn(Shipment $shipment): bool;

    /**
     * @param  Shipment  $original  The outbound shipment being returned (never itself a return).
     *
     * @throws ShipmentOperationFailed when the carrier rejects the return
     */
    public function createReturn(Shipment $original): ReturnResult;
}
