# Tests for core45/coreshop-shipping-core

The behaviour tests live in `tests/Feature` (helpers in `tests/Support`, namespace
`Core45\Shipping\Tests\`): the handler registry, the delivery point, `shipping:doctor`, the
migrations and the shipment lifecycle (ShipmentService, cash on delivery, order status sync,
relation managers, bulk Print labels action, label routes, returns). `FakeShipmentHandler` is a
carrier implementing the shipment capabilities except `ProvidesLabels`, `OrdersPickups` and `ReconcilesReturns` (see the skill).

The same tests run in two places.

## Standalone (in a clean clone of this package)

    composer install
    vendor/bin/pest
    vendor/bin/phpstan analyse

Testbench boots a bare Laravel app (`tests/TestCase.php`, bound in `tests/Pest.php`).
`tests/Fixtures` stands in for the Coreshop host, and only with the classes and columns the
package touches: the `App\` models (Order, OrderItem, User, Shipping, Currency, Country, History,
Product, SystemSetting, Seo404Error), `App\Enums\OrderStatus`, the Shield-style `OrderPolicy`
and `SystemSettingPolicy`, a stub `ShippingRateResolver`, the `admin` Filament panel with an
`OrderResource` carrying `ShipmentsRelationManager`, factories (`Database\Factories\`) and
migrations creating the host tables before the package migrations alter them. Larastan reads the
same fixtures (`phpstan.neon`). A test that reads `base_path('packages/coreshop-shipping-core/...')`
finds the package through a link the TestCase creates in the Testbench skeleton.

Carrier packages (core45/coreshop-inpost) reuse these fixtures from `vendor/`, so a new host
class or column a carrier needs belongs here.

## In the Coreshop host

    php artisan test --compact packages/coreshop-shipping-core/tests

The host's root `tests/Pest.php`, `phpunit.xml` and `autoload-dev` run the tests on its own
`Tests\TestCase` and real kernel; `tests/TestCase.php`, `tests/Pest.php` and `tests/Fixtures`
of this package are not loaded there.
