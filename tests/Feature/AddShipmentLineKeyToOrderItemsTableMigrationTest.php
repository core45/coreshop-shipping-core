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
function runAddShipmentLineKeyMigration(string $direction): void
{
    $migration = require __DIR__.'/../../database/migrations/2026_11_29_100000_add_shipment_line_key_to_order_items_table.php';
    assert($migration instanceof Migration && method_exists($migration, 'up') && method_exists($migration, 'down'));

    $migration->{$direction}();
}

it('adds a nullable shipment_line_key column to order_items through the package migrations', function (): void {
    expect(Schema::hasColumn('order_items', 'shipment_line_key'))->toBeTrue();
});

it('leaves the table unchanged when the column already exists', function (): void {
    runAddShipmentLineKeyMigration('up');

    expect(Schema::hasColumn('order_items', 'shipment_line_key'))->toBeTrue();
});

it('drops the column once and ignores a second rollback', function (): void {
    runAddShipmentLineKeyMigration('down');
    runAddShipmentLineKeyMigration('down');

    expect(Schema::hasColumn('order_items', 'shipment_line_key'))->toBeFalse();
});

it('restores the column after a rollback', function (): void {
    runAddShipmentLineKeyMigration('down');

    runAddShipmentLineKeyMigration('up');

    expect(Schema::hasColumn('order_items', 'shipment_line_key'))->toBeTrue();
});
