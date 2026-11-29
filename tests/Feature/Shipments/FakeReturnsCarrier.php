<?php

declare(strict_types=1);

namespace Core45\Shipping\Tests\Feature\Shipments;

use App\Models\Currency;
use Carbon\CarbonImmutable;
use Closure;
use Core45\Shipping\Contracts\Capabilities\CreatesReturns;
use Core45\Shipping\Contracts\Capabilities\ReconcilesReturns;
use Core45\Shipping\Contracts\ShippingHandler;
use Core45\Shipping\DeliveryPoint;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\Data\ReturnResult;
use Core45\Shipping\ShippingHandlerRegistry;
use Throwable;

/**
 * A carrier with the CreatesReturns and ReconcilesReturns capabilities, for the return-path
 * tests of shipping-core: it can refuse, fail without an answer, or accept, and counts its calls.
 */
final class FakeReturnsCarrier implements CreatesReturns, ReconcilesReturns, ShippingHandler
{
    public const string KEY = 'fake_returns';

    /** When set, createReturn() throws ShipmentOperationFailed with this message (a refusal). */
    public ?string $rejectWith = null;

    /** When set, createReturn() throws it (a timeout or 5xx: outcome unknown). */
    public ?Throwable $failWith = null;

    /** Runs inside createReturn(), e.g. to simulate a second admin clicking meanwhile. */
    public ?Closure $during = null;

    public int $calls = 0;

    /** adoptExistingReturn() calls, with the ids asked for. */
    public array $adopted = [];

    public static function register(): self
    {
        app()->forgetInstance(ShippingHandlerRegistry::class);
        app()->singleton(ShippingHandlerRegistry::class);

        $carrier = new self;
        app(ShippingHandlerRegistry::class)->extend($carrier);

        return $carrier;
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Fake returns carrier';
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

    public function carrierName(): string
    {
        return 'FakeCarrier';
    }

    public function returnsPanelName(): string
    {
        return 'FakeCarrier Returns';
    }

    public function returnReconciliationHint(Shipment $return): string
    {
        return 'reference fake-'.$return->id.'.';
    }

    public function adoptExistingReturn(Shipment $return, string $externalId): ReturnResult
    {
        $this->adopted[] = $externalId;

        if ($externalId === 'UNKNOWN') {
            throw ShipmentOperationFailed::carrier('No such return');
        }

        return new ReturnResult(
            externalId: $externalId,
            returnCode: 'FOUND',
            trackingNumber: 'RT-FOUND',
            expiresAt: CarbonImmutable::parse('2026-12-13T10:00:00Z'),
        );
    }

    public function canCreateReturn(Shipment $shipment): bool
    {
        return true;
    }

    public function createReturn(Shipment $original): ReturnResult
    {
        $this->calls++;

        if ($this->during instanceof Closure) {
            ($this->during)($original);
        }

        if ($this->rejectWith !== null) {
            throw ShipmentOperationFailed::carrier($this->rejectWith);
        }

        if ($this->failWith instanceof Throwable) {
            throw $this->failWith;
        }

        return new ReturnResult(
            externalId: 'RET-'.$original->id.'-'.$this->calls,
            returnCode: 'CODE'.$this->calls,
            trackingNumber: 'RT'.$original->id,
            expiresAt: CarbonImmutable::parse('2026-12-13T10:00:00Z'),
        );
    }
}
