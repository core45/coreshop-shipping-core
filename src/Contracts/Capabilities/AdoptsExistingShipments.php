<?php

declare(strict_types=1);

namespace Core45\Shipping\Contracts\Capabilities;

use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\Data\ShipmentResult;

/**
 * Optional capability of a ShippingHandler that looks shipments up by reference before
 * creating one (CreatesShipments): when it refuses a parcel it found because its data differs
 * (ShipmentOperationFailed::conflict()), the admin may adopt that parcel as the row's own, or
 * ignore it. Ignoring needs nothing from the carrier: the id joins
 * meta['previous_external_ids'], which the carrier's lookup must skip.
 */
interface AdoptsExistingShipments
{
    /**
     * The carrier's name as admins know it (e.g. "InPost"), for the Adopt and Ignore actions.
     */
    public function carrierName(): string;

    /**
     * Re-reads the carrier's shipment $externalId and returns it as this row's parcel, as the
     * carrier has it now: id, status, tracking number, raw response and, unlike a create
     * answer, its pickup point, parcel size and amounts (which differ from the row's).
     * Read-only at the carrier; called outside any DB transaction.
     *
     * @throws ShipmentOperationFailed when it may not be adopted (cancelled, rejected, another reference)
     */
    public function adoptExistingShipment(Shipment $shipment, string $externalId): ShipmentResult;
}
