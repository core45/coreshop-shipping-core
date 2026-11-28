<?php

declare(strict_types=1);

namespace Core45\Shipping;

/**
 * A pickup point (locker, POP, ...) as it was when the customer chose it.
 *
 * Immutable snapshot: orders store toArray() as-is, so a later change to the carrier's point
 * never alters an order, and sessions restore it with fromArray().
 *
 * @phpstan-type DeliveryPointArray array{handler: string, code: string, label: string, address_lines: list<string>, city: string, postcode: string, country: string}
 */
final readonly class DeliveryPoint
{
    /**
     * @param  string  $handler  The ShippingHandler key that resolved the point.
     * @param  string  $code  The provider's point id, e.g. an InPost point name.
     * @param  list<string>  $addressLines
     * @param  string  $country  ISO 3166-1 alpha-2 code.
     */
    public function __construct(
        public string $handler,
        public string $code,
        public string $label,
        public array $addressLines,
        public string $city,
        public string $postcode,
        public string $country,
    ) {}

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
        ];
    }

    /**
     * Rebuilds a snapshot written by toArray(), or returns null when the data is malformed:
     * a missing key, a value of the wrong type, an empty handler or code, or address lines
     * that are not a list of strings. Null lets a stale session degrade to "please choose
     * the point again" instead of failing checkout.
     *
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        $handler = $data['handler'] ?? null;
        $code = $data['code'] ?? null;
        $label = $data['label'] ?? null;
        $addressLines = $data['address_lines'] ?? null;
        $city = $data['city'] ?? null;
        $postcode = $data['postcode'] ?? null;
        $country = $data['country'] ?? null;

        if (!is_string($handler) || $handler === ''
            || !is_string($code) || $code === ''
            || !is_string($label)
            || !is_string($city)
            || !is_string($postcode)
            || !is_string($country)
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

        /** @var list<string> $addressLines */
        return new self($handler, $code, $label, $addressLines, $city, $postcode, $country);
    }
}
