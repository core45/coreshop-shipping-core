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

## 1.2.0

- `QuotesShippingPrices` capability: live carrier prices with the zone rate as fallback (INSTALL.md, Live prices and Pair 14), and the price lock (Pair 15).
- `DeliveryPoint::allowsCashOnDelivery()` for per-point cash on delivery (Pair 16).
- Wildcard keys and `door`/`point` values in `payment_rules.on_delivery_by_handler`, read through `OnDeliveryPaymentMap` (Pair 17).
- `ProvidesDoctorChecks` and `DoctorCheckProviders` for doctor checks that do not depend on a registered handler.
- `ShipmentResult::$forgetMetaKeys` and `ProvidesOperatorMessage` for carrier packages that guard a create call.
- Host adoption additions: picker props `handler` and `cash-on-delivery` (Pair 7) and the structured alternative address (INSTALL.md).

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
`CreatesReturns`, `ReconcilesReturns` (for a carrier that cannot find a return by reference: `carrierName()`, `returnsPanelName()`, `returnReconciliationHint()`, `adoptExistingReturn()`; Retry of a return of unknown outcome then needs the "I checked the carrier panel" checkbox and the row offers "Enter existing return id"), `OrdersPickups` (courier pickup of registered parcels), `AdoptsExistingShipments` (Adopt or Ignore a parcel the carrier refused for a reference mismatch). The admin shows an
action only when the handler implements it.

| Piece | Purpose |
|---|---|
| `shipments`, `shipment_events` tables | One row per parcel (bulk line or a separately shipped cart key); status history unique on (shipment, carrier status, time) |
| `Enums\ShipmentStatus` | created, confirmed, in_transit, ready_for_pickup, delivered, returned, cancelled, failed (string column, never a DB enum) |
| `Shipments\ShipmentService` | create (claims the line before calling the carrier), retry (claims the row under its lock; a Failed row's old carrier id moves to `meta['previous_external_ids']`), refresh / `applyTracking($shipment, $result, ?$expectedExternalId)` (idempotent; unknown carrier status kept raw; `refresh()` reads the carrier id before the call and passes it, so a stale answer changes nothing once a Retry has moved the row to another parcel), `markFailed($shipment, $message, ?$expectedExternalId)` (a rejection the carrier reports later; never fails a final shipment; same stale-id guard), `adoptExisting()` / `ignoreExisting()` (see below), cancel, createReturn, label, bulkLabels, `hasOpenReturn()` (ignores a registered return that `isExpiredUnusedReturn()`: still Created after `meta.return_expires_at`), `expireUnusedReturns()` (cancels those with a local `Cancelled` event and a note; run daily by `shipping:expire-returns`), `canAdoptExistingReturn()` / `adoptExistingReturn()` (link a return found in the carrier panel by id; needs a `ReconcilesReturns` handler and shares Retry's window) |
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

**Transient failures.** `Exceptions\ShipmentOperationFailed` has a `transient` flag: true when the carrier was unreachable, timed out or answered 5xx (`unexpected()` is transient), false for a refusal. A queued job may retry a transient failure and should drop a refusal.

**Reference mismatch.** A handler that looks shipments up by reference before creating one throws `ShipmentOperationFailed::conflict()` when the parcel it finds has other data. The row becomes Failed and keeps the id in `meta['conflicting_external_id']`. If the handler implements `Contracts\Capabilities\AdoptsExistingShipments` (`carrierName()`, `adoptExistingShipment()`), the shipments relation manager offers two row actions (permission `Update:Order`, with a confirm modal): "Adopt :carrier shipment :id" re-reads the parcel, claims the row like Retry and takes over its point, size and amounts; "Ignore shipment :id" moves the id to `meta['previous_external_ids']`, so Retry creates a new parcel.

**Cash on delivery across parcels.** The cap is the order total.
- Only a line whose handler's on-delivery method (`payment_rules.on_delivery_by_handler`) equals the order's payment method collects, and only for an unpaid order (`ShipmentService::collectsOnDelivery(Order, OrderShipmentLine)`). A cash on delivery amount above zero is refused (create, retry, adopt) for a line that does not collect, for example a paid order.
- `reservedCashOnDelivery(Order, ?int $exceptShipmentId)` is the COD of the order's outbound parcels that still collect or may: every status except Cancelled and Returned (delivered ones count, a returned parcel collected nothing). A Failed parcel counts only while it carries an unresolved conflicting carrier id (`meta['conflicting_external_id']`, not yet adopted or ignored), because that parcel may be live at the carrier. `remainingCashOnDelivery()` is the order total minus that sum.
- Only parcels in the order currency are summed. While a parcel in another currency exists (`hasCashOnDeliveryInOtherCurrency()`), cash on delivery is refused.
- `suggestedCashOnDelivery(Order, OrderShipmentLine)` proposes the Create form default. **Split per line** when the order's items record their line (`order_items.shipment_line_key`, written by the host `OrderCreator`, see INSTALL.md Pair 12; `splitsCashOnDeliveryByLine()`): the payable total (after the voucher and points discounts) is split by the gross value of the goods and shipping each line carries, largest remainder first, so the shares add up to the total to the minor unit (`cashOnDeliveryShare()`). Value no collecting line carries (virtual items, a line that does not collect, a line without a shipment handler) goes to the bulk line when it collects, else to the first collecting line, so no goods ship unpaid. Each parcel proposes its own share, capped at what is left to collect; the last collecting parcel still to be created proposes its share plus what the other parcels collect below theirs (capped at what is left); a Returned parcel's share is forfeited (it still holds its line); a cancelled or failed parcel frees its share. A separately shipped product whose line has no shipment handler (no `data['delivery_points']` entry, e.g. a pallet courier without a carrier package) is not a shipment line: its value is collected by the carrier line. **Older orders** (no item has a key) keep the old rule: the whole remainder goes to the first collecting parcel, and a separate line gets nothing only while the bulk line collects on delivery, can be shipped and has never shipped (`hasEverShipped()`, any status); once the bulk line has shipped, even if that parcel was cancelled or failed, the separate line gets the remainder. **Breaking for outside callers:** the old signature is gone, pass the order and the line.
- create, retry and adopt refuse an amount above what is left, checked under the order's row lock, so two parcels created at once cannot both take the remainder. Adopt rewrites the stored options with what it took over, and retry writes the amount columns (`cod_amount`, `currency`) it sends.
- **Older orders** (placed before the host wrote `shipment_line_key`, or on a shop without the column; doctor id `core.order_items_line_key` warns): later collecting parcels default to 0. The shipments table shows a Cash on delivery column with a warning on a parcel that collects nothing (on a split order only when the parcel's own share is above 0), a heading warning when parcels collect less than the order total, and a warning when parcels not yet delivered still collect on an order that is now paid. The admin can type an amount in the Create form to split the total.
- **Checkout:** a cart shipped only to lockers keeps payment hidden until a locker is chosen.

**Order deletion.** `shipments.order_id` is nullable and set to null when an order is force-deleted: shipments and events stay as the carrier audit trail (and the record of any COD), occupy no line, appear on no order page and their label download is refused. A soft-deleted order cancels nothing at the carrier.

**Notes.** `shipments.note` holds neutral information (a return that expired unused, instructions mail pending). The relation manager shows it in grey under the status badge. The Error column is for failures only.

## shipping:doctor

`php artisan shipping:doctor [--json]` checks the column, registered handlers, leftover
`DELIVERY_POINT_SHIPPING_ID` uses in `app/`, the shipments tables, the host adoption marker, `payment_rules`, and
every registered handler's `diagnose()`. Exit code 0 unless an error-severity check fails
(warnings never change it). `--json` prints one object `{ok, checks: [...]}` and nothing else.

## Tests

See `tests/README.md`: the tests live in `tests/Feature/`. Standalone, `composer install` then
`vendor/bin/pest` and `vendor/bin/phpstan analyse` (PHP 8.4 and 8.5; there is no hosted CI, so run
them locally before a release); inside the Coreshop host they run in the host suite.

## For agents

`INSTALL.md` is the install and host adoption procedure. The Boost guideline (`resources/boost/guidelines/core.blade.php`) and the skill `coreshop-shipping-development` (`resources/boost/skills/`) help when writing a carrier package.

## License

BSD-2-Clause. See `LICENSE`.
