<?php

declare(strict_types=1);

namespace Core45\Shipping\Contracts\Capabilities;

use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;

/**
 * Optional capability of a ShippingHandler: order a courier to collect registered parcels
 * from the shop (InPost: a ShipX dispatch order).
 */
interface OrdersPickups
{
    /**
     * Whether a pickup may be ordered for this shipment now (registered with the carrier, not
     * handed over yet, sent by courier pickup, no pickup ordered or pending for it).
     */
    public function canOrderPickup(Shipment $shipment): bool;

    /**
     * Orders one pickup for all of them. Implementations must claim the shipments before the
     * carrier call, so a double submit or a lost answer never orders a second courier.
     *
     * @param  non-empty-list<Shipment>  $shipments  All of this handler, each with canOrderPickup() true.
     * @return string the carrier's pickup (dispatch order) id
     *
     * @throws ShipmentOperationFailed when a shipment is not eligible, the shop data is incomplete or the carrier refuses
     */
    public function orderPickup(array $shipments): string;
}
