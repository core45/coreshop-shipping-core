<?php

declare(strict_types=1);

namespace Core45\Shipping\Tests;

use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Providers\Filament\AdminPanelProvider;
use Core45\Shipping\ShippingCoreServiceProvider;
use Illuminate\Foundation\Application;
use Orchestra\Testbench\TestCase as Orchestra;

/**
 * The standalone (Testbench) test case. The Coreshop host never loads it: inside the host the
 * same tests run on the host's own Tests\TestCase and real kernel (root tests/Pest.php).
 *
 * Standalone, tests/Fixtures stands in for the host: the App\ models, enums, policies and the
 * admin panel the package touches, plus migrations creating the host tables it alters.
 */
abstract class TestCase extends Orchestra
{
    /**
     * Registers the providers of the installed packages (Filament, Livewire, spatie/permission,
     * astrotomic/translatable and, for a carrier package, coreshop-shipping-core), as a host does.
     */
    protected $enablesPackageDiscoveries = true;

    /**
     * Package roots by directory name. Some tests read package files through
     * base_path('packages/<name>/...'), the monorepo layout of the host, so each root is linked
     * there inside the Testbench skeleton.
     *
     * @return array<string, string>
     */
    protected function packageRoots(): array
    {
        return ['coreshop-shipping-core' => dirname(__DIR__)];
    }

    /**
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            ShippingCoreServiceProvider::class,
            AppServiceProvider::class,
            AdminPanelProvider::class,
        ];
    }

    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('auth.providers.users.model', User::class);
        // As in the host (MySQL, and Laravel's default sqlite connection): foreign keys are enforced.
        $app['config']->set('database.connections.testing.foreign_key_constraints', true);
        $app['config']->set('translatable.locales', ['en', 'pl']);
        $app['config']->set('translatable.fallback_locale', 'en');

        $this->linkPackageRoots($app->basePath());
    }

    private function linkPackageRoots(string $basePath): void
    {
        foreach ($this->packageRoots() as $name => $root) {
            $link = $basePath.'/packages/'.$name;

            if (file_exists($link) || is_link($link)) {
                continue;
            }

            if (!is_dir(dirname($link))) {
                mkdir(dirname($link), 0755, true);
            }

            symlink($root, $link);
        }
    }
}
