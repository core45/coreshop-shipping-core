<?php

declare(strict_types=1);

namespace Core45\Shipping;

use Core45\Shipping\Console\ShippingDoctorCommand;
use Illuminate\Support\ServiceProvider;

final class ShippingCoreServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/coreshop-shipping.php', 'coreshop-shipping');

        // Bound here so the singleton exists before any provider's boot(). Carrier packages
        // must call extend() from boot(), never register(): providers load alphabetically
        // and Core45\InPost sorts before Core45\Shipping, so resolving the registry from a
        // register() would build a throwaway instance and the handler would vanish.
        $this->app->singleton(ShippingHandlerRegistry::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([ShippingDoctorCommand::class]);
        }

        $this->publishes([
            __DIR__.'/../config/coreshop-shipping.php' => config_path('coreshop-shipping.php'),
        ], 'coreshop-shipping-config');

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }
}
