<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Parcels registered with a carrier, one row per shipment (several per order: the bulk line
 * and every separately shipped locker line each get their own).
 *
 * active_key enforces "at most one active outbound shipment per order line" portably: the
 * Shipment model sets it to "{order_id}:{line_key}" while the shipment is active (not
 * cancelled, not failed) and not a return, and to NULL otherwise. A plain unique index
 * accepts any number of NULLs on both MySQL and SQLite, so no partial index or generated
 * column is needed. Writes that bypass the model (query-builder updates) must keep the
 * column in step themselves.
 *
 * order_id is nullable and set to NULL when the order row is deleted (force delete): the
 * shipment and its events stay as the carrier audit trail (and the record of any cash on
 * delivery). Soft-deleting an order changes nothing here and cancels nothing at the carrier.
 *
 * error holds a real failure of the last carrier call; note holds neutral information for the
 * admin (a return that expired unused, instructions mail still pending).
 *
 * Guarded by Schema::hasTable so a re-run, or a shop that already has the table, is safe.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('shipments')) {
            return;
        }

        Schema::create('shipments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->string('handler', 50)->index();
            // 'bulk' or the cart key (md5) of a separately shipped product.
            $table->string('line_key', 64)->nullable();
            $table->string('external_id', 100)->nullable()->index();
            $table->string('tracking_number', 100)->nullable()->index();
            // Core45\Shipping\Enums\ShipmentStatus; a string, never a database enum.
            $table->string('status', 50)->default('created')->index();
            $table->string('carrier_status', 100)->nullable();
            $table->json('parcel')->nullable();
            // Minor units of 'currency'.
            $table->integer('cod_amount')->nullable();
            $table->integer('insurance_amount')->nullable();
            $table->string('currency', 3);
            $table->string('reference', 100)->nullable();
            $table->string('target_point_code', 100)->nullable();
            $table->boolean('is_return')->default(false);
            $table->json('meta')->nullable();
            $table->text('error')->nullable();
            $table->text('note')->nullable();
            $table->string('active_key', 120)->nullable()->unique();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();

            $table->index(['order_id', 'line_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipments');
    }
};
