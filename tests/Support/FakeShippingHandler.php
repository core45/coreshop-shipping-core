<?php

declare(strict_types=1);

namespace Core45\Shipping\Tests\Support;

use App\Models\Currency;
use Core45\Shipping\Contracts\ShippingHandler;
use Core45\Shipping\DeliveryPoint;
use Core45\Shipping\Doctor\DoctorCheck;

final readonly class FakeShippingHandler implements ShippingHandler
{
    /**
     * @param  array<string, DeliveryPoint>  $points  Resolvable points by code.
     * @param  list<DoctorCheck>  $diagnoseChecks
     */
    public function __construct(
        private string $key = 'fake_locker',
        private bool $requiresDeliveryPoint = true,
        private ?string $pickerComponent = null,
        private bool $supportsCod = false,
        private ?int $maxCod = null,
        private array $points = [],
        private array $diagnoseChecks = [],
    ) {}

    public function key(): string
    {
        return $this->key;
    }

    public function label(): string
    {
        return 'Fake locker';
    }

    public function requiresDeliveryPoint(): bool
    {
        return $this->requiresDeliveryPoint;
    }

    public function pickerComponent(): ?string
    {
        return $this->pickerComponent;
    }

    public function resolvePoint(string $code): ?DeliveryPoint
    {
        return $this->points[$code] ?? null;
    }

    public function supportsCashOnDelivery(): bool
    {
        return $this->supportsCod;
    }

    public function maxCashOnDeliveryAmount(Currency $currency): ?int
    {
        return $this->maxCod;
    }

    public function diagnose(): array
    {
        return $this->diagnoseChecks;
    }
}
