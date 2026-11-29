<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Test fixture: the Coreshop host tables the shipping packages read or alter, with only the
 * columns they use. The package migrations (shippings.handler, order_items.shipment_line_key,
 * shipments, ...) run after this one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('preferred_locale', 10)->nullable();
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('countries', static function (Blueprint $table): void {
            $table->id();
            $table->boolean('active')->default(true);
            $table->string('short_code', 2);
            $table->string('iso3', 3)->nullable();
            $table->unsignedInteger('phone_prefix')->nullable();
            $table->string('name')->nullable();
            $table->timestamps();
        });

        Schema::create('currencies', static function (Blueprint $table): void {
            $table->id();
            $table->string('code', 3)->unique();
            $table->string('symbol')->nullable();
            $table->boolean('main_currency')->default(false);
            $table->boolean('active')->default(true);
            $table->decimal('exchange_rate', 16, 6)->default(1);
            $table->unsignedSmallInteger('iso4217_code')->nullable();
            $table->timestamps();
        });

        Schema::create('shippings', static function (Blueprint $table): void {
            $table->id();
            $table->boolean('active')->default(true);
            $table->unsignedInteger('price')->default(0);
            $table->decimal('tax', 5, 2)->default(0);
            $table->boolean('shipping_separate')->default(false);
            $table->text('notes')->nullable();
            $table->boolean('free_shipping_active')->default(false);
            $table->unsignedInteger('free_shipping_from')->nullable();
            $table->boolean('calculate_weight_coefficient')->default(false);
            $table->unsignedInteger('bulk_capacity')->default(0);
            $table->timestamps();
        });

        Schema::create('shipping_translations', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shipping_id')->constrained()->cascadeOnDelete();
            $table->string('locale')->index();
            $table->string('name')->nullable();
            $table->text('description')->nullable();
            $table->unique(['shipping_id', 'locale']);
        });

        Schema::create('shipping_zones', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('key', 50)->nullable()->unique();
            $table->boolean('active')->default(true)->index();
            $table->boolean('is_servable')->default(true);
            $table->boolean('is_fallback')->default(false);
            $table->string('redirect_url')->nullable();
            $table->timestamps();
        });

        Schema::create('shipping_zone_rates', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shipping_id')->constrained('shippings')->cascadeOnDelete();
            $table->foreignId('shipping_zone_id')->constrained('shipping_zones')->cascadeOnDelete();
            $table->unsignedInteger('price');
            $table->string('free_shipping_policy', 50)->default('inherit');
            $table->unsignedInteger('free_shipping_from')->nullable();
            $table->timestamps();
            $table->unique(['shipping_id', 'shipping_zone_id'], 'shipping_zone_rates_shipping_zone_unique');
        });

        Schema::create('products', static function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->unsignedInteger('width_mm')->nullable();
            $table->unsignedInteger('height_mm')->nullable();
            $table->unsignedInteger('depth_mm')->nullable();
            $table->unsignedInteger('unit_weight_g')->nullable();
            $table->unsignedInteger('weight_coefficient')->default(0);
            $table->timestamps();
        });

        Schema::create('orders', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->string('uuid')->unique();
            $table->boolean('paid')->default(false);
            $table->timestamp('first_paid_at')->nullable();
            $table->integer('total')->default(0);
            $table->integer('total_in_currency')->nullable();
            $table->string('currency_code', 3)->nullable();
            $table->unsignedInteger('payment_method_id')->nullable();
            $table->unsignedTinyInteger('status_id')->nullable();
            $table->string('first_name')->nullable();
            $table->string('family_name')->nullable();
            $table->string('contact_email')->nullable();
            $table->boolean('is_company')->default(false);
            $table->string('company_name')->nullable();
            $table->string('street')->nullable();
            $table->string('postal_code')->nullable();
            $table->string('city')->nullable();
            $table->string('shipping_street', 255)->nullable();
            $table->string('shipping_postal_code', 20)->nullable();
            $table->string('shipping_city', 255)->nullable();
            $table->string('phone')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('country_id')->nullable();
            $table->foreignId('shipping_country_id')->nullable();
            $table->foreignId('shipping_id')->nullable();
            $table->string('locale', 10)->nullable();
            $table->json('data')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('order_items', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id');
            $table->boolean('is_reward')->default(false);
            $table->boolean('is_virtual')->default(false);
            $table->nullableMorphs('itemable');
            $table->string('item_name')->nullable();
            $table->string('sku')->nullable();
            $table->text('item_description')->nullable();
            $table->string('currency', 3)->nullable();
            $table->unsignedInteger('quantity')->default(1);
            $table->string('unit')->nullable();
            $table->integer('unit_price')->default(0);
            $table->decimal('tax', 5, 2)->nullable();
            $table->json('features')->nullable();
            $table->timestamps();
        });

        Schema::create('history', static function (Blueprint $table): void {
            $table->id();
            $table->morphs('historyable');
            $table->string('event');
            $table->text('details')->nullable();
            $table->foreignId('user_id')->nullable();
            $table->json('data')->nullable();
            $table->boolean('client_notified')->default(false);
            $table->timestamps();
        });

        Schema::create('system_settings', static function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::create('seo_404_errors', static function (Blueprint $table): void {
            $table->id();
            $table->string('url');
            $table->timestamps();
        });
    }
};
