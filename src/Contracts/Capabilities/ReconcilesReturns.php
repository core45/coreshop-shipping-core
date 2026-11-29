<?php

declare(strict_types=1);

namespace Core45\Shipping\Contracts\Capabilities;

use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\Data\ReturnResult;

/**
 * Optional capability of a ShippingHandler with CreatesReturns whose carrier cannot look a
 * return up by the reference it was sent with, only by its own id (InPost Returns). After a
 * create call ended without an answer the return may exist, and a Retry would register a
 * second one. So Retry asks the admin to check the carrier panel first (the hint below says
 * what to look for), and a return found there is entered by id and read, never created again.
 */
interface ReconcilesReturns
{
    /**
     * The carrier's name as admins know it (e.g. "InPost").
     */
    public function carrierName(): string;

    /**
     * The name of the carrier panel where returns are listed, as admins know it (e.g. "InPost
     * Returns", not the parcel panel), for the Retry checkbox and the adopt form.
     */
    public function returnsPanelName(): string;

    /**
     * What the admin looks for in the carrier panel to find this row's return: the references
     * it was (or would have been) sent with, e.g. client reference and order number.
     */
    public function returnReconciliationHint(Shipment $return): string;

    /**
     * Reads the carrier's return $externalId and returns it as this row's return (id, code,
     * tracking number, expiry). Read-only at the carrier; called outside any DB transaction.
     *
     * @throws ShipmentOperationFailed when the carrier has no such return or it belongs to another order
     */
    public function adoptExistingReturn(Shipment $return, string $externalId): ReturnResult;
}
