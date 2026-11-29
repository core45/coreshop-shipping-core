<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Checkout\ShippingRateResolver;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Test fixture: stands in for the Coreshop host's AppServiceProvider. It loads the host tables
 * the packages expect (orders, shippings, order_items, ...); their file names sort before every
 * package migration, so the package migrations that alter them run after they exist. The
 * host's named login route is where the 'auth' middleware sends a guest.
 */
class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(ShippingRateResolver::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(dirname(__DIR__, 2).'/database/migrations');

        Route::middleware('web')->get('login', static fn (): string => 'login')->name('login');
    }
}
