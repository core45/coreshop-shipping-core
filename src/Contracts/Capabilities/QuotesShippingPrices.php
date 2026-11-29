<?php

declare(strict_types=1);

namespace Core45\Shipping\Contracts\Capabilities;

use Core45\Shipping\Pricing\ShippingPriceQuote;
use Core45\Shipping\Pricing\ShippingPriceRequest;

/**
 * Optional capability of a ShippingHandler: ask the carrier for a live price instead of using
 * the shop's zone rates. Handlers without it are unaffected.
 */
interface QuotesShippingPrices
{
    /**
     * Quotes the price now. Implementations must enforce their own short timeout.
     *
     * @return ShippingPriceQuote|null null when the handler cannot quote now (the caller falls back to the zone rates)
     */
    public function quoteShipping(ShippingPriceRequest $request): ?ShippingPriceQuote;

    /**
     * A request the doctor may quote to prove the connection works, with selfTest set to true.
     *
     * @return ShippingPriceRequest|null null when no self-test is possible now (the doctor skips the quote call)
     */
    public function quoteSelfTestRequest(): ?ShippingPriceRequest;
}
