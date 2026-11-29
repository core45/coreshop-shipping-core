<?php

declare(strict_types=1);

namespace Core45\Shipping\Console;

use Core45\Shipping\Shipments\ShipmentService;
use Illuminate\Console\Command;

/**
 * Cancels returns the carrier registered but the customer never sent before they expired
 * (ShipmentService::expireUnusedReturns()). Scheduled daily by ShippingCoreServiceProvider;
 * an expired return already stops counting as open before the sweep runs.
 */
final class ExpireReturnsCommand extends Command
{
    public const string NAME = 'shipping:expire-returns';

    protected $signature = 'shipping:expire-returns';

    protected $description = 'Cancel returns that expired without being sent';

    public function handle(ShipmentService $shipments): int
    {
        $expired = $shipments->expireUnusedReturns();

        $this->info("Cancelled {$expired} expired return(s).");

        return self::SUCCESS;
    }
}
