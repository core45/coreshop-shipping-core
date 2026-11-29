<?php

declare(strict_types=1);

namespace Core45\Shipping\Pricing;

use InvalidArgumentException;

/**
 * What a handler needs to quote a live price: the destination, the parcels and the goods value.
 */
final readonly class ShippingPriceRequest
{
    /**
     * @param  int  $shippingId  The shippings row the quote is for.
     * @param  list<Parcel>  $parcels  At least one.
     * @param  int  $goodsValue  Value of the goods in minor units of $currency (insurance, COD limits).
     * @param  int|null  $cashOnDeliveryAmount  Minor units to collect on delivery; null means prepaid.
     * @param  bool  $selfTest  True only on requests from QuotesShippingPrices::quoteSelfTestRequest(); a handler may skip its breaker and budget for them.
     *
     * @throws InvalidArgumentException when the parcel list is empty
     */
    public function __construct(
        public int $shippingId,
        public string $countryCode,
        public ?string $postcode,
        public ?string $city,
        public ?string $pointCode,
        public array $parcels,
        public int $goodsValue,
        public string $currency,
        public ?int $cashOnDeliveryAmount = null,
        public bool $selfTest = false,
    ) {
        if ($parcels === []) {
            throw new InvalidArgumentException('A shipping price request needs at least one parcel.');
        }
    }

    /**
     * A stable hash of every field, e.g. as a quote cache key.
     */
    public function fingerprint(): string
    {
        return sha1(json_encode([
            $this->shippingId,
            $this->countryCode,
            $this->postcode,
            $this->city,
            $this->pointCode,
            array_map(static fn (Parcel $parcel): array => [$parcel->weightGrams, $parcel->lengthMm, $parcel->widthMm, $parcel->heightMm], $this->parcels),
            $this->goodsValue,
            $this->currency,
            $this->cashOnDeliveryAmount,
            $this->selfTest,
        ], JSON_THROW_ON_ERROR));
    }
}
