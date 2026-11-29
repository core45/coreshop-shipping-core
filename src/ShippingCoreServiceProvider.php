<?php

declare(strict_types=1);

namespace Core45\Shipping;

use App\Models\Order;
use Core45\Shipping\Console\ExpireReturnsCommand;
use Core45\Shipping\Console\ShippingDoctorCommand;
use Core45\Shipping\Contracts\ResolvesOrderShipmentLines;
use Core45\Shipping\Doctor\DoctorCheckProviders;
use Core45\Shipping\Doctor\ShippingDoctor;
use Core45\Shipping\Events\ShipmentStatusChanged;
use Core45\Shipping\Listeners\SyncOrderStatusFromShipment;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Policies\ShipmentPolicy;
use Core45\Shipping\Shipments\OrderDataShipmentLines;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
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

        // Carrier packages register ProvidesDoctorChecks classes with DoctorCheckProviders::add() from boot().
        $this->app->singleton(DoctorCheckProviders::class);
        $this->app->bind(ShippingDoctor::class, fn ($app): ShippingDoctor => new ShippingDoctor(
            $app->make(ShippingHandlerRegistry::class),
            null,
            $app->make(DoctorCheckProviders::class)->classes(),
        ));

        // A host whose order data has another shape binds its own resolver.
        $this->app->bindIf(ResolvesOrderShipmentLines::class, OrderDataShipmentLines::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([ShippingDoctorCommand::class, ExpireReturnsCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $this->scheduleReturnExpiry($schedule);
        });

        $this->publishes([
            __DIR__.'/../config/coreshop-shipping.php' => config_path('coreshop-shipping.php'),
        ], 'coreshop-shipping-config');

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'coreshop-shipping');
        $this->loadRoutesFrom(__DIR__.'/../routes/admin.php');

        // The order gets $order->shipments() without an edit to the host model.
        Order::resolveRelationUsing('shipments', static fn (Order $order) => $order->hasMany(Shipment::class));

        // The admin panel runs with strictAuthorization(): a model without a policy is a 500.
        Gate::policy(Shipment::class, ShipmentPolicy::class);

        Event::listen(ShipmentStatusChanged::class, [SyncOrderStatusFromShipment::class, 'handle']);
    }

    /**
     * Daily at 04:40: expired unused returns become Cancelled. The overlap lock expires after
     * 60 minutes, so a crashed run never blocks the next; onOneServer() keeps a multi-server
     * deploy from running it twice.
     */
    public function scheduleReturnExpiry(Schedule $schedule): void
    {
        $schedule->command(ExpireReturnsCommand::NAME)
            ->dailyAt('04:40')
            ->withoutOverlapping(60)
            ->onOneServer();
    }
}
