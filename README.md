# core45/coreshop-shipping-core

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

## shipping:doctor

`php artisan shipping:doctor [--json]` checks the column, registered handlers, leftover
`DELIVERY_POINT_SHIPPING_ID` uses in `app/`, the host adoption marker, `payment_rules`, and
every registered handler's `diagnose()`. Exit code 0 unless an error-severity check fails
(warnings never change it). `--json` prints one object `{ok, checks: [...]}` and nothing else.

## License

BSD-2-Clause. See `LICENSE`.
