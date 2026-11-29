<?php

declare(strict_types=1);

namespace Core45\Shipping;

/**
 * A pickup point (locker, POP, ...) as it was when the customer chose it.
 *
 * Immutable snapshot: orders store toArray() as-is, so a later change to the carrier's point
 * never alters an order, and sessions restore it with fromArray().
 *
 * Stored snapshots outlive code versions, so any field added later must be optional with a
 * default and fromArray() must keep reading arrays written without it.
 *
 * Sessions store only {handler, code}. Order creation must re-resolve the point through
 * registry->get($handler)?->resolvePoint($code); a snapshot is never trusted as proof that
 * the point is valid.
 *
 * @phpstan-type DeliveryPointArray array{handler: string, code: string, label: string, address_lines: list<string>, city: string, postcode: string, country: string, meta: array<string, scalar|null>}
 */
final readonly class DeliveryPoint
{
    /** Meta key a carrier sets to false/0/"0" when the point cannot collect cash on delivery. */
    public const string META_CASH_ON_DELIVERY = 'cash_on_delivery';

    /**
     * @param  string  $handler  The ShippingHandler key that resolved the point.
     * @param  string  $code  The provider's point id, e.g. an InPost point name.
     * @param  list<string>  $addressLines
     * @param  string  $country  ISO 3166-1 alpha-2 code, upper case.
     * @param  array<string, scalar|null>  $meta  Carrier-specific extras (opening hours, ...).
     */
    public function __construct(
        public string $handler,
        public string $code,
        public string $label,
        public array $addressLines,
        public string $city,
        public string $postcode,
        public string $country,
        public array $meta = [],
    ) {}

    /**
     * False only when the meta flag is false, 0 or "0"; an absent key or any other value allows it.
     */
    public function allowsCashOnDelivery(): bool
    {
        return !array_key_exists(self::META_CASH_ON_DELIVERY, $this->meta)
            || !in_array($this->meta[self::META_CASH_ON_DELIVERY], [false, 0, '0'], true);
    }

    /**
     * @return DeliveryPointArray
     */
    public function toArray(): array
    {
        return [
            'handler' => $this->handler,
            'code' => $this->code,
            'label' => $this->label,
            'address_lines' => $this->addressLines,
            'city' => $this->city,
            'postcode' => $this->postcode,
            'country' => $this->country,
            'meta' => $this->meta,
        ];
    }

    /**
     * Rebuilds a snapshot written by toArray(), or returns null when the data is malformed:
     * a missing key, a value of the wrong type, an empty handler or code, or address lines
     * that are not a list of strings. Null lets a stale session degrade to "please choose
     * the point again" instead of failing checkout.
     *
     * @param  mixed  $data  Anything read from a session or JSON column.
     */
    public static function fromArray(mixed $data): ?self
    {
        if (!is_array($data)) {
            return null;
        }

        $handler = $data['handler'] ?? null;
        $code = $data['code'] ?? null;
        $label = $data['label'] ?? null;
        $addressLines = $data['address_lines'] ?? null;
        $city = $data['city'] ?? null;
        $postcode = $data['postcode'] ?? null;
        $country = $data['country'] ?? null;

        if (!is_string($handler) || $handler === ''
            || !is_string($code) || trim($code) === ''
            || !is_string($label)
            || !is_string($city)
            || !is_string($postcode)
            || !is_string($country) || preg_match('/^[A-Z]{2}\z/', $country) !== 1
            || !is_array($addressLines)
            || !array_is_list($addressLines)
        ) {
            return null;
        }

        foreach ($addressLines as $line) {
            if (!is_string($line)) {
                return null;
            }
        }

        $meta = $data['meta'] ?? [];

        if (!is_array($meta)) {
            return null;
        }

        foreach ($meta as $metaKey => $metaValue) {
            if (!is_string($metaKey) || !is_scalar($metaValue) && $metaValue !== null) {
                return null;
            }
        }

        /** @var list<string> $addressLines */
        /** @var array<string, scalar|null> $meta */
        return new self($handler, $code, $label, $addressLines, $city, $postcode, $country, $meta);
    }
}
