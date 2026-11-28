<?php

declare(strict_types=1);

namespace Core45\Shipping\Contracts;

use App\Models\Order;
use Core45\Shipping\Shipments\Data\OrderShipmentLine;

/**
 * Splits an order into the lines that travel as separate parcels, each with its handler and
 * pickup point. Bound in the container; a host whose order data differs binds its own.
 */
interface ResolvesOrderShipmentLines
{
    /**
     * Lines bound to a registered-or-not handler key; lines with no handler (ordinary methods)
     * are left out.
     *
     * @return list<OrderShipmentLine>
     */
    public function lines(Order $order): array;
}
