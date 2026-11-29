<?php

declare(strict_types=1);

namespace Core45\Shipping\Contracts;

use Core45\Shipping\DeliveryPoint;

/**
 * Optional, for shops migrating old order readers: a ShippingHandler whose orders stored a
 * carrier-specific payload in orders.data before shipping-core implements this, so the host
 * keeps writing that payload without knowing the handler's class.
 *
 * The host's order creator writes data[legacyOrderDataKey()] = legacyOrderData($point) next to
 * the carrier-neutral data['delivery_point'], under the same condition (a line ships to the
 * point). New handlers do not implement it: new readers use data['delivery_point'].
 */
interface ProvidesLegacyOrderData
{
    /**
     * The orders.data key of the payload, e.g. 'paczkomat'. Never one of the keys the host
     * writes itself ('delivery_point', 'delivery_points', 'shipping_destination'): the host
     * does not let a legacy payload replace them.
     */
    public function legacyOrderDataKey(): string;

    /**
     * The payload for an order shipping to $point, or null to write nothing (for example when
     * the point's row is gone).
     *
     * @return array<string, mixed>|null
     */
    public function legacyOrderData(DeliveryPoint $point): ?array;
}
