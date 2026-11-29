<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Records on every order item which shipment line carries it: 'bulk'
 * (OrderShipmentLine::BULK), the cart key of a separately shipped product, or null for an item
 * that ships nowhere (a virtual product). ShipmentService splits the order's cash on delivery
 * across the parcels by these keys; an order whose items all have null keeps the old rule (the
 * first collecting parcel collects the whole total).
 *
 * Guarded both ways so re-runs, and shops that already have the column, are safe. No backfill:
 * old order items cannot be mapped to their lines.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('order_items') || Schema::hasColumn('order_items', 'shipment_line_key')) {
            return;
        }

        Schema::table('order_items', function (Blueprint $table): void {
            $table->string('shipment_line_key', 64)->nullable();
        });
    }

    /**
     * Rollback always drops the column, including on a shop that had it before this package
     * was installed: the migration cannot tell who created it.
     */
    public function down(): void
    {
        if (!Schema::hasTable('order_items') || !Schema::hasColumn('order_items', 'shipment_line_key')) {
            return;
        }

        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropColumn('shipment_line_key');
        });
    }
};
