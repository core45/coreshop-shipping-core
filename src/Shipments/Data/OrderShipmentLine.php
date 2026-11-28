<?php

declare(strict_types=1);

namespace Core45\Shipping\Shipments\Data;

/**
 * One part of an order that travels as its own parcel: the bulk line, or a product shipped
 * separately (keyed by its cart key).
 */
final readonly class OrderShipmentLine
{
    public const string BULK = 'bulk';

    /**
     * @param  string  $key  'bulk' or the cart key of a separately shipped product.
     * @param  string  $handler  The shipping handler key that ships this line.
     * @param  string|null  $targetPointCode  The pickup point code, when the handler needs one.
     */
    public function __construct(
        public string $key,
        public string $handler,
        public ?string $targetPointCode = null,
    ) {}

    public function isBulk(): bool
    {
        return $this->key === self::BULK;
    }
}
