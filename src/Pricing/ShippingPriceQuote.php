<?php

declare(strict_types=1);

namespace Core45\Shipping\Pricing;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * A live carrier price for one request.
 */
final readonly class ShippingPriceQuote
{
    /**
     * @param  int  $grossAmount  Gross price in minor units of $currency.
     * @param  string  $currency  ISO 4217 code the carrier priced in.
     * @param  CarbonImmutable  $quotedAt  When the carrier answered.
     *
     * @throws InvalidArgumentException when the amount is negative
     */
    public function __construct(
        public int $grossAmount,
        public string $currency,
        public CarbonImmutable $quotedAt,
    ) {
        if ($grossAmount < 0) {
            throw new InvalidArgumentException('A shipping quote amount cannot be negative.');
        }
    }
}
