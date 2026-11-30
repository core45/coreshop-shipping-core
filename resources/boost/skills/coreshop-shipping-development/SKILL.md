---
name: coreshop-shipping-development
description: Write a carrier package or handler on core45/coreshop-shipping-core. Covers the ShippingHandler contract, registry registration, DeliveryPoint rules, shipment capabilities and their idempotency rules, shipping:doctor checks, and the host-suite test pattern with the fake handlers.
license: BSD-2-Clause
metadata:
  author: core45
---

# Coreshop shipping development

To install or adopt shipping-core in a shop, do not use this file. Read `vendor/core45/coreshop-shipping-core/INSTALL.md`.
This file is for writing a carrier package (for example `core45/coreshop-inpost`) or a new handler.

## When to activate

- A task adds or changes a class that implements `Core45\Shipping\Contracts\ShippingHandler`.
- A task touches `shipments`, `ShipmentService`, a capability interface, or `shipping:doctor`.
- A task reads or writes a delivery point in a session or an order.

## The contract

`Core45\Shipping\Contracts\ShippingHandler` methods:

| Method | Rule |
|---|---|
| `key()` | Stable. Stored in `shippings.handler`. Matches `/^[a-z][a-z0-9_]{0,49}\z/`. Never starts with an underscore. |
| `label()` | Translated name for admin selects and checkout text. |
| `requiresDeliveryPoint()` | True when the customer must pick a point. |
| `pickerComponent()` | Livewire component name, or null. It dispatches `ShippingHandler::DELIVERY_POINT_SELECTED_EVENT` with `handler` and `code`. |
| `resolvePoint(string $code)` | Server-side lookup. Returns null for an unknown point and for a point that is not operating. |
| `supportsCashOnDelivery()` | Cash on delivery is offered only when this is true and the next method returns non-null. |
| `maxCashOnDeliveryAmount(Currency)` | Minor units. Read from the package config. Null means "not available", never "no limit". Return `PHP_INT_MAX` for no limit. |
| `diagnose()` | List of `DoctorCheck`. |

A broker that serves several carriers registers one handler key per carrier, so cash on delivery stays per carrier.

## The registry

Register in the service provider's `boot()`. Never in `register()`.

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

Why: providers are discovered alphabetically and every `register()` runs before any `boot()`. The registry singleton is bound in shipping-core's `register()`. A carrier package that sorts before `Core45\Shipping` and resolves the registry in its own `register()` gets a throwaway instance, and its handler silently disappears.

`extend()` throws `InvalidShippingHandlerKey` for a duplicate or malformed key. `get(null)` and `get('unknown')` return null. `has()` is the boolean form. `all()` is keyed by handler key.

The constant `ShippingHandlerRegistry::NO_HANDLER_KEY` (`_no_handler`) stands for "no handler" in config arrays. `ShippingHandlerRegistry::CONTRACT_VERSION` is what the host's `coreshop-shipping.adopted` must reach.

## DeliveryPoint rules

- `Core45\Shipping\DeliveryPoint` is an immutable snapshot: handler, code, label, address lines, city, postcode, country (ISO alpha-2, upper case), meta.
- Sessions store only `{handler, code}`. Never store a point object or a numeric id.
- Always re-resolve: `registry->get($handler)?->resolvePoint($code)`. Check that the result has the same handler and code that were asked for. A snapshot is never proof that the point is valid.
- Orders store `toArray()` as it was at order time. Later changes at the carrier never change an order.
- `fromArray()` returns null for malformed data. A field added later must be optional with a default, because old snapshots outlive code versions. Keep `meta` values scalar or null.
- A forged browser event can carry any payload. Event listeners take untyped parameters and validate.

## Capabilities (shipment lifecycle)

A handler opts in by implementing interfaces in `Core45\Shipping\Contracts\Capabilities`. The admin shows an action only when the handler implements the interface and its guard method allows it.

| Interface | Methods | Rules |
|---|---|---|
| `CreatesShipments` | `shipmentOptions(Order)`, `createShipment(ShipmentRequest)` | Called outside any DB transaction. **Idempotent per** `$request->shipment->id` / `$request->reference`: look the shipment up by reference first (adopt a hit only when its point, size and amounts match the request, and never one of the ids in `meta['previous_external_ids']`), or send the row id as the carrier's idempotency key. Return the carrier id synchronously in `ShipmentResult::$externalId`. A row without an external id counts as a lost call and becomes retryable after `ShipmentService::STUCK_AFTER_MINUTES` (10). Filling the id later from a job would let Retry register a second parcel. Throw `ShipmentOperationFailed` with an admin-readable message on rejection. |
| `ProvidesLabels` | `hasLabel()`, `shipmentLabel()` | Labels are streamed through an authenticated route and never stored. The method is not named `label()` because that is the handler's display name. |
| `ProvidesBulkLabels` | `shipmentLabels(list)` | Extends `ProvidesLabels`. At most `MAX_LABELS` (100) per call, all of this handler. |
| `TracksShipments` | `track()`, `trackingUrl()` | Returning events already stored is fine. A webhook re-fetches through `track()` (from a queued job, not inside the webhook request) and calls `ShipmentService::applyTracking()`. Never trust webhook content: re-fetch. Keep an unknown carrier status raw with a null mapped status. When the carrier is unreachable, times out or answers 5xx, throw `ShipmentOperationFailed::carrier($message, transient: true)`, so a queued refresh can release itself and try again (`unexpected()` is transient too). A rejection the carrier reports after the create call goes through `ShipmentService::markFailed()`. Pass the carrier id the answer was read for (`expectedExternalId`, read before the call): a Retry may have moved the row to a new parcel meanwhile, and the stale answer is then dropped. `ShipmentService::refresh()` does this for `track()` results. |
| `CancelsShipments` | `canCancel()`, `cancel()` | Return false when the carrier refuses (too late). Throw only on call failure. |
| `CreatesReturns` | `canCreateReturn()`, `createReturn()` | `canCreateReturn()` is false when the shop has no returns agreement. `createReturn()` runs outside any DB transaction, after core claimed an `is_return` row (`meta['return_of']` = the original id). Throw `ShipmentOperationFailed` only for a certain refusal (the row becomes Failed and Create return is offered again); any other exception means the outcome is unknown: the row stays open and Retry calls `createReturn()` again for it after `STUCK_AFTER_MINUTES`, so send the claimed row id as an idempotency key when the carrier has one. Put the expiry in `ReturnResult::$expiresAt` (stored as `meta['return_expires_at']`). Never return a label URL that carries a token. |
| `AdoptsExistingShipments` | `carrierName()`, `adoptExistingShipment(Shipment, id)` | For a carrier whose create looks shipments up by reference. When the hit differs from the request, throw `ShipmentOperationFailed::conflict($message, $foundId)`: core keeps the id in `meta['conflicting_external_id']` of the Failed row and offers Adopt and Ignore. Adopt calls `adoptExistingShipment()` (read-only: re-read the shipment, refuse a cancelled, rejected or other-reference one) and takes over its point, size and amounts from `ShipmentResult`; Ignore moves the id to `meta['previous_external_ids']`, which the lookup must skip. |
| `ReconcilesReturns` | `carrierName()`, `returnReconciliationHint(Shipment)`, `adoptExistingReturn(Shipment, id)` | For a `CreatesReturns` carrier that looks a return up by id only, never by reference. Retry of a return of unknown outcome then shows the hint (the references to search for in the carrier panel) and needs the admin's "I checked" checkbox; a return found there is entered by id and `adoptExistingReturn()` reads it (read-only, refuse another order's) instead of creating a second one. Core also stops counting a Created return with an external id as open once `meta['return_expires_at']` has passed, and `shipping:expire-returns` (daily) cancels it. |
| `OrdersPickups` | `canOrderPickup()`, `orderPickup(list)` | Returns the carrier's pickup id. Claim the shipments under row locks (in id order) before the carrier call; a lost answer keeps the claim until an admin has checked the carrier panel. Never let a claim expire on its own. |

Rules for every capability:
- Statuses are the string-backed enum `ShipmentStatus`. Never add a database enum column.
- `ShipmentService` owns state. A handler never writes the `shipments` table itself.
- Repeating a call with the same input must not create a second parcel, a second event row or a second tracking mail.
- Events `ShipmentCreated` and `ShipmentStatusChanged` dispatch after commit.

## Doctor checks a carrier package should add

Return them from `diagnose()`. Each is a `DoctorCheck`: `id`, `passed`, `severity`, `message`, optional `file`, `anchor`, `fix`, `installSection`.

- Id is unique and starts with the handler key (`inpost_locker.token`). A duplicate makes core add `core.duplicate_ids`.
- A failed check gives an exact `file`, an exact `anchor` string, a one-line `fix` and an `installSection` that names a heading of the package's `INSTALL.md`.
- Severity `error` makes `shipping:doctor` exit 1. Use `warning` for optional things.
- Prefer local checks in `diagnose()`: config, tables, rows and bound handler keys. A handler may make short, read-only calls to the carrier API (for example "is this token accepted"), but only while its credentials are set, with a short timeout (InPost: 5 seconds), and it must never fail or call anything when the credentials are absent (report "not configured" instead).
- If `diagnose()` throws, core reports `handler.<key>.diagnose` as a failure. Catch expected failures (for example a missing column) and return a failed check instead.
- Typical checks: required config present, a `shippings` row bound to the key, a schedule entry exists, a webhook secret set.

## Test pattern

Behaviour tests live in the package (`packages/coreshop-shipping-core/tests`, namespace `Core45\Shipping\Tests`) and run in the host suite (the contract type-hints the host's `App\Models\Currency`); standalone, the package's own Testbench setup with host fixtures runs the same tests (`tests/README.md`). Put tests under the package `tests/Feature`.

Fakes live in the package `tests/Support`:
- `FakeShippingHandler`: key, point requirement, picker, cash on delivery limits, resolvable points and doctor checks through constructor arguments.
- `FakeQuotingHandler`: implements `QuotesShippingPrices` (not the shipment capabilities). The constructor takes only `key`; public properties `quote` (returned by `quoteShipping()`), `selfTestRequest` (returned by `quoteSelfTestRequest()`) and `failWith` (a `Throwable` thrown by `quoteShipping()`) configure it, and `quoted` records the requests.
- `FakeShipmentHandler`: implements `AdoptsExistingShipments`, `CancelsShipments`, `CreatesReturns`, `CreatesShipments`, `ProvidesBulkLabels` and `TracksShipments`, but not `ProvidesLabels`, `OrdersPickups`, `ReconcilesReturns` or `QuotesShippingPrices`; the constructor takes only `key`. Public properties switch behaviour: `rejectCreationWith`, `failCreationWith`, `duringCreate`, `createdStatus`, `tracking`, `cancellable`, `returnsAvailable`, `labelsAvailable`, `conflictWith` (a carrier parcel id: `createShipment()` throws `ShipmentOperationFailed::conflict()` with it) and `adoptResult` (the `ShipmentResult` that `adoptExistingShipment()` returns; by default one with the given external id).

```php
use Core45\Shipping\Tests\Support\FakeShippingHandler;

beforeEach(function (): void {
    $this->handler = new FakeShippingHandler(key: 'fake_locker', points: [...]);
    app(ShippingHandlerRegistry::class)->extend($this->handler);
});
```

Write tests first. Cover: the happy path, a retry that must not duplicate, an unknown handler, a malformed point, and a forged event payload. Run the narrow set:

```bash
php artisan test --compact --filter=Shipping
```

Read the `testing-best-practices` skill before writing tests.
