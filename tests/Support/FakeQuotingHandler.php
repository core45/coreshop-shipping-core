<?php

declare(strict_types=1);

namespace Core45\Shipping\Tests\Support;

use App\Models\Currency;
use Core45\Shipping\Contracts\Capabilities\QuotesShippingPrices;
use Core45\Shipping\Contracts\ShippingHandler;
use Core45\Shipping\DeliveryPoint;
use Core45\Shipping\Pricing\ShippingPriceQuote;
use Core45\Shipping\Pricing\ShippingPriceRequest;
use Throwable;

/**
 * A handler with the live-price capability, for testing quote self-test checks. Configure it
 * through its public properties; it records the requests it quoted.
 */
final class FakeQuotingHandler implements QuotesShippingPrices, ShippingHandler
{
    public ?ShippingPriceQuote $quote = null;

    public ?ShippingPriceRequest $selfTestRequest = null;

    public ?Throwable $failWith = null;

    /** @var list<ShippingPriceRequest> */
    public array $quoted = [];

    public function __construct(
        private readonly string $key = 'fake_quoting',
    ) {}

    public function key(): string
    {
        return $this->key;
    }

    public function label(): string
    {
        return 'Fake quoting carrier';
    }

    public function requiresDeliveryPoint(): bool
    {
        return false;
    }

    public function pickerComponent(): ?string
    {
        return null;
    }

    public function resolvePoint(string $code): ?DeliveryPoint
    {
        return null;
    }

    public function supportsCashOnDelivery(): bool
    {
        return false;
    }

    public function maxCashOnDeliveryAmount(Currency $currency): ?int
    {
        return null;
    }

    public function diagnose(): array
    {
        return [];
    }

    public function quoteShipping(ShippingPriceRequest $request): ?ShippingPriceQuote
    {
        $this->quoted[] = $request;

        if ($this->failWith instanceof Throwable) {
            throw $this->failWith;
        }

        return $this->quote;
    }

    public function quoteSelfTestRequest(): ?ShippingPriceRequest
    {
        return $this->selfTestRequest;
    }
}
