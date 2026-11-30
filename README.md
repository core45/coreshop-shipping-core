# core45/coreshop-shipping-core

**Install with an AI agent.** Run `composer require core45/coreshop-shipping-core`, then tell any agent:

> Install and configure core45/coreshop-shipping-core by following vendor/core45/coreshop-shipping-core/INSTALL.md.

The file names the exact commands and the host edits. `php artisan shipping:doctor` exits 0 when the install is done.

Shipping handler contract, handler registry, delivery point snapshot and the
`shippings.handler` column for Coreshop.

Carrier packages (`core45/coreshop-inpost`, `core45/coreshop-apaczka`) depend on this package.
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
| `payment_rules.on_delivery_payment_ids` | `[2, 10]` | Payment ids that mean "pay when the parcel is collected". The default ids are an example numbering: use the ids of your shop's payment methods table |
| `order_status_sync` | `true` | Order status sync and tracking mail; the system setting `shipping.order_status_sync` wins |
| `admin_route_prefix` | `admin/coreshop-shipping` | URL prefix of the label download routes |
| `payment_rules.on_delivery_by_handler` | `['_no_handler' => 2, 'inpost_locker' => 10]` (example ids) | Which on-delivery id goes with which handler key. A key may be a wildcard such as `apaczka_*` with `['door' => id, 'point' => id]` (read it through `OnDeliveryPaymentMap`) |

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

## Delivery points, the session and order data

- `DeliveryPoint` is a readonly snapshot (`handler`, `code`, label, address lines, city, postcode, country, scalar `meta`). An order stores it as is (`toArray()`), so later point changes at the carrier never alter an order.
- Host duty: the checkout session stores only `{handler, code}`, never a resolved point or a numeric id, and every reader re-resolves it through the registry and checks that the result has the handler and code that were asked for. An old session holding an integer `delivery_point_id` is ignored: the customer picks again. The package ships no session code; the host implements this in Pairs 3 and 4 of INSTALL.md.
- Host duty: the checkout fingerprint (the version a wallet payment compares) uses `handler:code` of the re-resolved point (Pair 4 in INSTALL.md), so wallet intents created before the host adopted this contract mismatch once.
- The host's order creator writes the carrier-neutral `orders.data['delivery_point']` and, for a separately shipped line, `data['delivery_points'][cartKey]`. A handler that implements `ProvidesLegacyOrderData` also gets its old payload written under `legacyOrderDataKey()` (InPost: `data['paczkomat']`) for readers that predate shipping-core. New readers use `data['delivery_point']`. `OrderDataShipmentLines` reads these keys; a host with other order data binds its own `ResolvesOrderShipmentLines`. The host steps are Pairs 3 to 5 in INSTALL.md.

## Payment rules

`payment_rules` (see Configuration) says which payment id means "pay on delivery" for which handler key; the handler says whether cash on delivery is possible at all. Prepaid methods are always allowed. The host's checkout offers an on-delivery method only for the bulk line's handler, only while the handler's limit allows the charge, fails closed on anything unknown, and never forces a method. The full rule list (separate lines, virtual carts, wallets) is in INSTALL.md, Payment rules; `ShipmentService` reads the same map to decide which parcel collects cash on delivery. Doctor ids: `core.payment_rules` (error: the shape is wrong, for example an id of `on_delivery_by_handler` missing from `on_delivery_payment_ids`, an invalid wildcard, or a `door`/`point` pair with other keys), `core.payment_rules.handlers` (warning: a key is not a registered handler).

## Shipments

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
| `Listeners\SyncOrderStatusFromShipment` | Confirmed or later sets the order to SHIPPED and mails the tracking link once per shipment; all delivered sets DELIVERED; never downgrades. Switch: system setting `shipping.order_status_sync`, fallback `coreshop-shipping.order_status_sync` (default true) |
| `Policies\ShipmentPolicy` | Delegates to the host Order policy (`viewAny`, `view`, `update`) |
| Routes `coreshop-shipping.shipments.label`, `coreshop-shipping.labels.bulk` | Authenticated, policy-checked label downloads with `Cache-Control: no-store` |
| `Filament\RelationManagers\ShipmentsRelationManager` | Host adds it to `OrderResource::getRelations()` |
| `Filament\Actions\PrintShipmentLabelsBulkAction` | Host adds `PrintShipmentLabelsBulkAction::make()` to the orders table bulk actions |

`$order->shipments()` is added with `Order::resolveRelationUsing()`; the host model needs no
edit. Order lines come from `Contracts\ResolvesOrderShipmentLines` (default
`Shipments\OrderDataShipmentLines`, reading `orders.data`); a host with other order data binds
its own.

**Transient failures.** `Exceptions\ShipmentOperationFailed` has a `transient` flag: true when the carrier was unreachable, timed out or answered 5xx (`unexpected()` is transient), false for a refusal. A queued job may retry a transient failure and should drop a refusal.

**Reference mismatch.** A handler that looks shipments up by reference before creating one throws `ShipmentOperationFailed::conflict()` when the parcel it finds has other data. The row becomes Failed and keeps the id in `meta['conflicting_external_id']`. If the handler implements `Contracts\Capabilities\AdoptsExistingShipments` (`carrierName()`, `adoptExistingShipment()`), the shipments relation manager offers two row actions (each calls `can('update', $shipment)`, with a confirm modal; `ShipmentPolicy::update` delegates to the host's Order policy `update` ability, in a Filament Shield shop typically `Update:Order`): "Adopt :carrier shipment :id" re-reads the parcel, claims the row like Retry and takes over its point, size and amounts; "Ignore shipment :id" moves the id to `meta['previous_external_ids']`, so Retry creates a new parcel.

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
(warnings never change it). `--json` prints one object `{ok, checks: [...]}` and nothing else. Each check has `id`, `passed`, `severity`, `message`, `file`, `anchor`, `fix`, `install_section` (the INSTALL.md heading that explains the fix).

Core check ids:

| Id | Severity when it fails | Meaning |
|---|---|---|
| `core.database` | error | The database could not be queried |
| `core.column` | error (missing column), warning (not indexed) | `shippings.handler` exists and is indexed |
| `core.handlers_registered` | error | Every non-null `shippings.handler` is a registered handler |
| `core.shipments_tables` | error | `shipments` and `shipment_events` exist |
| `core.order_items_line_key` | warning | `order_items.shipment_line_key` exists |
| `core.legacy_constant` | error | No `DELIVERY_POINT_SHIPPING_ID` left in `app/` |
| `host.adoption.marker` | error | `coreshop-shipping.adopted` reached the contract version |
| `core.payment_rules`, `core.payment_rules.handlers` | error, warning | See Payment rules |
| `core.quote.{handlerKey}` | warning | The live-price self-test of a quoting handler |
| `core.doctor_provider.{name}` | error | A provider registered with `DoctorCheckProviders` could not run |
| `core.duplicate_ids` | warning | Two checks share an id |
| `handler.{key}.diagnose` | error | A handler's `diagnose()` threw |

Carrier checks come from `diagnose()` and from `DoctorCheckProviders`, and are documented by the carrier package.

## Commands

| Command | Purpose |
|---|---|
| `shipping:doctor [--json]` | The checks above |
| `shipping:expire-returns` | Cancels, locally only, registered returns that expired unused (`meta.return_expires_at` passed). Scheduled by the package daily at 04:40 (`withoutOverlapping`, `onOneServer`); check with `php artisan schedule:list \| grep -i return` |

## Adding a carrier package

1. A package `core45/coreshop-<carrier>` that depends on `core45/coreshop-shipping-core` and is required directly in the host `composer.json` (Boost ignores indirect packages).
2. A class implementing `Contracts\ShippingHandler`. A broker that serves several carriers registers **one handler key per carrier**, so cash on delivery limits stay per carrier.
3. Register it with `ShippingHandlerRegistry::extend()` in the provider's `boot()`, never `register()`.
4. Read limits and credentials from the package's own config, never from shipping-core. `maxCashOnDeliveryAmount()` returns minor units.
5. Implement only the capability interfaces the carrier supports; the admin follows.
6. `diagnose()` returns `DoctorCheck` items. Without credentials it warns and never fails, so a fresh clone still passes. Ids start with the handler key.
7. Add the handler key and its on-delivery payment id to `payment_rules.on_delivery_by_handler` (host config), when the carrier collects cash on delivery.
8. Ship an install command that binds a `shippings` row (idempotent, with `--dry-run`) and an `INSTALL.md` that sends the host-adoption steps to this package's INSTALL.md.
9. The skill `coreshop-shipping-development` (`resources/boost/skills/`) lists the idempotency rules of every capability.

## Tests

Testing pattern for a carrier package: put tests under the package `tests/Feature`, fake the carrier with `Http::fake` (a test never calls a live API), use in-memory SQLite, and register a fake handler in `beforeEach`. The package ships fakes in `tests/Support` (namespace `Core45\Shipping\Tests\Support\`): `FakeShippingHandler` (constructor arguments: key, point requirement, picker, cash on delivery support and limit, points, doctor checks), `FakeShipmentHandler` (implements `AdoptsExistingShipments`, `CancelsShipments`, `CreatesReturns`, `CreatesShipments`, `ProvidesBulkLabels` and `TracksShipments`, but not `ProvidesLabels`, `OrdersPickups`, `ReconcilesReturns` or `QuotesShippingPrices`; behaviour is switched by public properties) and `FakeQuotingHandler` (implements `QuotesShippingPrices` only, not the shipment capabilities; constructor takes only `key`, and the public properties `quote`, `selfTestRequest`, `failWith` and the recorded `quoted` set what it returns and throws). Cover the happy path, a retry that must not duplicate, an unknown handler, a malformed point and a forged event payload. Run the narrow set, for example `php artisan test --compact vendor/core45/coreshop-<carrier>/tests` (monorepo: `packages/coreshop-<carrier>/tests`).

See `tests/README.md`: the tests live in `tests/Feature/`. Standalone, `composer install` then
`vendor/bin/pest` and `vendor/bin/phpstan analyse` (PHP 8.4 and 8.5; there is no hosted CI, so run
them locally before a release); inside the Coreshop host they run in the host suite.

## For agents

`INSTALL.md` is the install and host adoption procedure. The Boost guideline (`resources/boost/guidelines/core.blade.php`) and the skill `coreshop-shipping-development` (`resources/boost/skills/`) help when writing a carrier package.

## License

BSD-2-Clause. See `LICENSE`.
