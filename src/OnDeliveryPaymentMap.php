<?php

declare(strict_types=1);

namespace Core45\Shipping;

/**
 * Reads coreshop-shipping.payment_rules.on_delivery_by_handler: which on-delivery payment
 * method id belongs to a shipping handler key.
 *
 * A key is either exact ('inpost_locker') or a wildcard ('apaczka_*', matches 'apaczka_21').
 * An exact key beats a wildcard, and the longest wildcard prefix beats a shorter one. A value
 * is a payment id, or ['door' => id, 'point' => id]: the handler's requiresDeliveryPoint()
 * picks one. '_no_handler' matches exactly only.
 */
final readonly class OnDeliveryPaymentMap
{
    /** A wildcard key: a handler key prefix ending in an underscore, then a star. */
    public const string WILDCARD_PATTERN = '/^[a-z][a-z0-9_]*_\*\z/';

    public function __construct(private ShippingHandlerRegistry $registry) {}

    /**
     * The on-delivery payment method id for a handler key, or null when none is configured.
     */
    public function paymentIdFor(string $handlerKey): ?int
    {
        $map = $this->map();
        $value = $map[$handlerKey] ?? $this->wildcardValue($map, $handlerKey);

        if (is_int($value)) {
            return $value;
        }

        if (!is_array($value) || !is_int($value['door'] ?? null) || !is_int($value['point'] ?? null)) {
            return null;
        }

        $handler = $this->registry->get($handlerKey);

        if ($handler === null) {
            return null;
        }

        return $handler->requiresDeliveryPoint() ? $value['point'] : $value['door'];
    }

    /**
     * Every payment id the map names, once each.
     *
     * @return list<int>
     */
    public function paymentIds(): array
    {
        $ids = [];

        foreach ($this->map() as $value) {
            foreach (is_array($value) ? $value : [$value] as $id) {
                if (is_int($id)) {
                    $ids[$id] = $id;
                }
            }
        }

        return array_values($ids);
    }

    /**
     * @param  array<string, mixed>  $map
     */
    private function wildcardValue(array $map, string $handlerKey): mixed
    {
        $bestLength = -1;
        $value = null;

        foreach ($map as $key => $candidate) {
            $key = (string) $key;

            if (preg_match(self::WILDCARD_PATTERN, $key) !== 1) {
                continue;
            }

            $prefix = substr($key, 0, -1);

            if (str_starts_with($handlerKey, $prefix) && strlen($prefix) > $bestLength) {
                $bestLength = strlen($prefix);
                $value = $candidate;
            }
        }

        return $value;
    }

    /**
     * @return array<string, mixed>
     */
    private function map(): array
    {
        $map = config('coreshop-shipping.payment_rules.on_delivery_by_handler');

        return is_array($map) ? $map : [];
    }
}
