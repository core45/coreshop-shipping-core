<?php

declare(strict_types=1);

namespace Core45\Shipping\Contracts\Capabilities;

use App\Models\Order;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Shipments\Data\ShipmentCreationOptions;
use Core45\Shipping\Shipments\Data\ShipmentRequest;
use Core45\Shipping\Shipments\Data\ShipmentResult;

/**
 * Optional capability of a ShippingHandler: register a parcel with the carrier.
 *
 * The admin's Create shipment and Retry actions appear only for order lines whose handler
 * implements this interface.
 */
interface CreatesShipments
{
    /**
     * The choices the Create shipment form offers for this order: parcel templates, sending
     * methods (D7 per-shipment override) and whether insurance can be declared. Read the
     * shop's defaults from settings or config here, never hardcode them.
     */
    public function shipmentOptions(Order $order): ShipmentCreationOptions;

    /**
     * Registers the parcel. Called once per claimed shipments row, outside any database
     * transaction, so a slow carrier never holds a lock.
     *
     * Must be idempotent per $request->shipment->id / $request->reference: when a call ends
     * without an answer (timeout, crash) the row stays active with the outcome unknown, and
     * Retry calls this again for the same row. Look the shipment up by reference first, or
     * send the row id as the carrier's idempotency key, so a retry never registers a second
     * parcel.
     *
     * Return the carrier's shipment id synchronously in ShipmentResult::$externalId. A row
     * left without an external id counts as a lost call and becomes retryable after
     * ShipmentService::STUCK_AFTER_MINUTES; filling the id in later from a job would let a
     * Retry click register a second parcel.
     *
     * @throws ShipmentOperationFailed with an admin-readable message when the carrier rejects the
     *                                 shipment; the row becomes Failed with that message and can be retried
     */
    public function createShipment(ShipmentRequest $request): ShipmentResult;
}
