<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Status history of a shipment as reported by the carrier. The unique key on (shipment,
 * carrier status, time) makes a repeated webhook or tracking refresh a no-op.
 *
 * occurred_at is a DATETIME (not TIMESTAMP) stored in UTC with whole seconds, so the unique
 * key compares the same way on MySQL and SQLite and is not shifted by a session time zone.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('shipment_events')) {
            return;
        }

        Schema::create('shipment_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shipment_id')->constrained('shipments')->cascadeOnDelete();
            $table->string('carrier_status', 100);
            // Mapped Core45\Shipping\Enums\ShipmentStatus; null when the carrier status is unknown.
            $table->string('status', 50)->nullable();
            $table->dateTime('occurred_at');
            $table->json('payload')->nullable();
            // True for an event the shop recorded itself (the create result, an admin cancel), stamped
            // with the shop's clock: those never take part in the newest-carrier-event comparison.
            $table->boolean('is_local')->default(false);
            $table->timestamps();

            $table->unique(['shipment_id', 'carrier_status', 'occurred_at'], 'shipment_events_unique_event');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipment_events');
    }
};
