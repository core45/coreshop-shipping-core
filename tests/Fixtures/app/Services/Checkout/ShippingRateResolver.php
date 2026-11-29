<?php

declare(strict_types=1);

namespace App\Services\Checkout;

use Illuminate\Support\Collection;

/**
 * Test fixture: the Coreshop host's shipping rate resolver. The packages only flush its per-request
 * cache of zone rates (bound scoped, as in the host).
 */
class ShippingRateResolver
{
    /** @var array<int, Collection<int, mixed>> */
    private array $ratesByZone = [];

    public function forgetCache(): void
    {
        $this->ratesByZone = [];
    }
}
