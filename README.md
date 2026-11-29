# core45/coreshop-shipping-core

**Install with an AI agent.** Run `composer require core45/coreshop-shipping-core`, then tell any agent:

> Install and configure core45/coreshop-shipping-core by following vendor/core45/coreshop-shipping-core/INSTALL.md.

The file names the exact commands and the host edits. `php artisan shipping:doctor` exits 0 when the install is done.

Shipping handler contract, handler registry, delivery point snapshot and the
`shippings.handler` column for Coreshop.

Carrier packages (`core45/coreshop-inpost`, later apaczka.pl) depend on this package.
Ordinary shipping methods ("Kurier" and friends) are plain `shippings` rows priced by
zones and rates in the host; they need no handler. Like the payments packages, this is
**not** a generic Laravel package: it assumes the Coreshop kernel (`App\Models\Currency`,
the `shippings` table). The `coreshop-` prefix says so deliberately.

## Installation

```bash
composer require core45/coreshop-shipping-core
php artisan migrate                                          # adds shippings.handler
php artisan vendor:publish --tag=coreshop-shipping-config     # host adoption (see below)
```

The migration is guarded with `Schema::hasColumn` in both directions, so it is safe to
re-run and safe on a shop that already has the column. It does **not** bind any row to a
handler: id 1 is not the locker row in every shop, so each shop binds its rows explicitly.

## Configuration

`config/coreshop-shipping.php` (package defaults; no `.env` variables):

| Key | Default | Purpose |
|---|---|---|
| `adopted` | `0` | Host adoption marker: the contract version the host checkout code is adapted to. The host sets `1` in its own published file once adopted |
| `payment_rules.on_delivery_payment_ids` | `[2, 10]` | Payment ids that mean "pay when the parcel is collected" |
| `order_status_sync` | `true` | D8 order status sync and tracking mail; the system setting `shipping.order_status_sync` wins |
| `admin_route_prefix` | `admin/coreshop-shipping` | URL prefix of the label download routes |
| `payment_rules.on_delivery_by_handler` | `['_no_handler' => 2, 'inpost_locker' => 10]` | Which on-delivery id goes with which handler key |

`_no_handler` (`ShippingHandlerRegistry::NO_HANDLER_KEY`) stands for a row whose
`handler` is null. PHP arrays cannot hold a null key, and real handler keys can never start
with an underscore, so it cannot collide with a carrier.

`mergeConfigFrom()` is shallow: a host file that sets `payment_rules` replaces the whole
array and must restate both keys.

## What it provides

| Piece | Purpose |
|---|---|
| `Contracts\ShippingHandler` | Key, label, delivery-point picker and lookup, cash-on-delivery capability, `diagnose()` |
| `Contracts\ProvidesLegacyOrderData` | Optional, for shops migrating old order readers: the orders.data key and payload a handler's orders stored before shipping-core |
| `ShippingHandlerRegistry` | Singleton. `extend()`, `get()`, `has()`, `all()` |
| `DeliveryPoint` | Readonly snapshot of a pickup point; `toArray()` / `fromArray()` (null on malformed input) |
| `Doctor\DoctorCheck`, `Doctor\DoctorSeverity` | One check result for `shipping:doctor` |

## Registering a handler from a package

Call `extend()` from your service provider's **`boot()`**, never `register()`:

```php
public function register(): void
{
    $this->mergeConfigFrom(__DIR__.'/../config/mycarrier.php', 'mycarrier');
}

public function boot(): void
{
    $this->app->make(ShippingHandlerRegistry::class)->extend(new MyCarrierHandler());
}
```

The registry singleton is bound in this package's `register()`. Discovered providers load
alphabetically, and every `register()` runs before any `boot()`: a carrier package that
sorts before `Core45\Shipping` (`Core45\InPost` does) and resolves the registry from
`register()` gets a throwaway instance, and its handler silently disappears.

`extend()` throws `Exceptions\InvalidShippingHandlerKey` when the key is already
registered or is not lowercase letters, digits and underscores starting with a letter
(at most 50 characters, the column width). `get()` returns null for a null or unknown key;
the host treats a row with an unknown non-null handler as unavailable (fail closed).

`maxCashOnDeliveryAmount(Currency)` returns minor units. Null means cash on delivery is not
available in that currency, never "no limit".

## Shipments (Phase 2b)

Carrier-neutral shipment lifecycle. A handler opts in by implementing any of the optional
capability interfaces in `Contracts\Capabilities`: `CreatesShipments`, `ProvidesLabels`,
`ProvidesBulkLabels` (max 100 per call), `TracksShipments`, `CancelsShipments`,
`CreatesReturns`, `OrdersPickups` (courier pickup of registered parcels). The admin shows an
action only when the handler implements it.

| Piece | Purpose |
|---|---|
| `shipments`, `shipment_events` tables | One row per parcel (bulk line or a separately shipped cart key); status history unique on (shipment, carrier status, time) |
| `Enums\ShipmentStatus` | created, confirmed, in_transit, ready_for_pickup, delivered, returned, cancelled, failed (string column, never a DB enum) |
| `Shipments\ShipmentService` | create (claims the line before calling the carrier), retry (claims the row under its lock; a Failed row's old carrier id moves to `meta['previous_external_ids']`), refresh / `applyTracking()` (idempotent; unknown carrier status kept raw), `markFailed()` (a rejection the carrier reports later; never fails a final shipment), cancel, createReturn, label, bulkLabels |
| `Events\ShipmentCreated`, `Events\ShipmentStatusChanged` | Dispatched after commit |
| `Listeners\SyncOrderStatusFromShipment` | D8: confirmed or later sets the order to SHIPPED and mails the tracking link once per shipment; all delivered sets DELIVERED; never downgrades. Switch: system setting `shipping.order_status_sync`, fallback `coreshop-shipping.order_status_sync` (default true) |
| `Policies\ShipmentPolicy` | Delegates to the host Order policy (`viewAny`, `view`, `update`) |
| Routes `coreshop-shipping.shipments.label`, `coreshop-shipping.labels.bulk` | Authenticated, policy-checked label downloads with `Cache-Control: no-store` |
| `Filament\RelationManagers\ShipmentsRelationManager` | Host adds it to `OrderResource::getRelations()` |
| `Filament\Actions\PrintShipmentLabelsBulkAction` | Host adds `PrintShipmentLabelsBulkAction::make()` to the orders table bulk actions |

`$order->shipments()` is added with `Order::resolveRelationUsing()`; the host model needs no
edit. Order lines come from `Contracts\ResolvesOrderShipmentLines` (default
`Shipments\OrderDataShipmentLines`, reading `orders.data`); a host with other order data binds
its own.

## shipping:doctor

`php artisan shipping:doctor [--json]` checks the column, registered handlers, leftover
`DELIVERY_POINT_SHIPPING_ID` uses in `app/`, the shipments tables, the host adoption marker, `payment_rules`, and
every registered handler's `diagnose()`. Exit code 0 unless an error-severity check fails
(warnings never change it). `--json` prints one object `{ok, checks: [...]}` and nothing else.

## For agents

`INSTALL.md` is the install and host adoption procedure. The Boost guideline (`resources/boost/guidelines/core.blade.php`) and the skill `coreshop-shipping-development` (`resources/boost/skills/`) help when writing a carrier package.

## License

BSD-2-Clause. See `LICENSE`.
