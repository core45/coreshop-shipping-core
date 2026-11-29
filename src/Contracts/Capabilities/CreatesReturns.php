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
     * Registers the return. Called outside any database transaction, after ShipmentService
     * claimed an is_return row for it (meta['return_of'] = $original->id), so a double click
     * finds the open return.
     *
     * Throw ShipmentOperationFailed only when the return certainly does not exist (a refusal,
     * missing data): the row becomes Failed and Create return is offered again. Any other
     * exception (timeout, 5xx) means the outcome is unknown: the row stays open and Retry calls
     * this again for the same claimed row after ShipmentService::STUCK_AFTER_MINUTES, so send
     * that row's id as the carrier's idempotency key when it has one.
     *
     * Never return a label URL that carries a token: ReturnResult is stored in shipments.meta.
     *
     * @param  Shipment  $original  The outbound shipment being returned (never itself a return).
     *
     * @throws ShipmentOperationFailed when the carrier rejects the return
     */
    public function createReturn(Shipment $original): ReturnResult;
}
