<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/*
 * RefreshDatabase has already run the package migration (loadMigrationsFrom), so the column
 * exists when each case starts.
 */

/**
 * @param  'up'|'down'  $direction
 */
function runAddHandlerToShippingsMigration(string $direction): void
{
    $migration = require base_path('packages/coreshop-shipping-core/database/migrations/2026_11_28_000000_add_handler_to_shippings_table.php');
    assert($migration instanceof Migration && method_exists($migration, 'up') && method_exists($migration, 'down'));

    $migration->{$direction}();
}

it('adds an indexed handler column through the package migrations', function (): void {
    expect(Schema::hasColumn('shippings', 'handler'))->toBeTrue()
        ->and(Schema::hasIndex('shippings', ['handler']))->toBeTrue();
});

it('leaves the table unchanged when the column already exists', function (): void {
    runAddHandlerToShippingsMigration('up');

    expect(Schema::hasColumn('shippings', 'handler'))->toBeTrue()
        ->and(Schema::hasIndex('shippings', ['handler']))->toBeTrue();
});

it('drops the column once and ignores a second rollback', function (): void {
    runAddHandlerToShippingsMigration('down');
    runAddHandlerToShippingsMigration('down');

    expect(Schema::hasColumn('shippings', 'handler'))->toBeFalse();
});

it('restores the indexed column after a rollback', function (): void {
    runAddHandlerToShippingsMigration('down');

    runAddHandlerToShippingsMigration('up');

    expect(Schema::hasColumn('shippings', 'handler'))->toBeTrue()
        ->and(Schema::hasIndex('shippings', ['handler']))->toBeTrue();
});

it('adds the missing index when the column already exists without one', function (): void {
    Schema::table('shippings', function ($table): void {
        $table->dropIndex(['handler']);
    });
    expect(Schema::hasIndex('shippings', ['handler']))->toBeFalse();

    runAddHandlerToShippingsMigration('up');

    expect(Schema::hasColumn('shippings', 'handler'))->toBeTrue()
        ->and(Schema::hasIndex('shippings', ['handler']))->toBeTrue();
});
