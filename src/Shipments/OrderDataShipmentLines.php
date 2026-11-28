<?php

declare(strict_types=1);

namespace Core45\Shipping\Shipments;

use App\Models\Order;
use App\Models\Shipping;
use Core45\Shipping\Contracts\ResolvesOrderShipmentLines;
use Core45\Shipping\Shipments\Data\OrderShipmentLine;
use Core45\Shipping\ShippingHandlerRegistry;

/**
 * Reads the order lines from the order data Coreshop's OrderCreator writes:
 *
 * - bulk line: the order's shipping row (orders.shipping_id) when it has a handler; its point
 *   is data['delivery_point'] (the shipping-core snapshot), falling back to the legacy
 *   data['paczkomat']['delivery_point']['name'] written before shipping-core. A point is
 *   attached only when the line's handler is registered and requires one: a courier order
 *   whose customer once picked a locker may still carry a stale point in the order data;
 * - separate lines: data['delivery_points'][cartKey]. Their handler is the entry's own
 *   'handler' when present, else the handler of the shared data['delivery_point'] (D3: one
 *   point shared by every locker line). A legacy entry with neither is skipped.
 */
final readonly class OrderDataShipmentLines implements ResolvesOrderShipmentLines
{
    public function __construct(
        private ShippingHandlerRegistry $registry,
    ) {}

    public function lines(Order $order): array
    {
        $data = is_array($order->data) ? $order->data : [];
        $point = is_array($data['delivery_point'] ?? null) ? $data['delivery_point'] : [];
        $pointHandler = self::string($point['handler'] ?? null);
        $pointCode = self::string($point['code'] ?? null);
        $legacyPointCode = self::string($data['paczkomat']['delivery_point']['name'] ?? null);

        $lines = [];
        $shipping = $order->shipping;
        $bulkHandler = $shipping instanceof Shipping ? self::string($shipping->handler) : null;

        if ($bulkHandler !== null) {
            $lines[] = new OrderShipmentLine(
                key: OrderShipmentLine::BULK,
                handler: $bulkHandler,
                targetPointCode: $this->needsPoint($bulkHandler)
                    ? ($pointCode !== null ? ($pointHandler === null || $pointHandler === $bulkHandler ? $pointCode : null) : $legacyPointCode)
                    : null,
            );
        }

        $separate = is_array($data['delivery_points'] ?? null) ? $data['delivery_points'] : [];

        foreach ($separate as $cartKey => $entry) {
            if (!is_array($entry) || !is_string($cartKey) || $cartKey === OrderShipmentLine::BULK) {
                continue;
            }

            $handler = self::string($entry['handler'] ?? null) ?? $pointHandler;

            if ($handler === null) {
                continue;
            }

            $lines[] = new OrderShipmentLine(
                key: $cartKey,
                handler: $handler,
                targetPointCode: $this->needsPoint($handler) ? (self::string($entry['code'] ?? null) ?? self::string($entry['name'] ?? null)) : null,
            );
        }

        return $lines;
    }

    private function needsPoint(string $handler): bool
    {
        return $this->registry->get($handler)?->requiresDeliveryPoint() ?? false;
    }

    private static function string(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
