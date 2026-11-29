# Tests for core45/coreshop-shipping-core

The behaviour tests live in this package (`tests/Feature`, helpers in `tests/Support`,
namespace `Core45\Shipping\Tests\`):

- `tests/Feature/ShippingHandlerRegistryTest.php`, `DeliveryPointTest.php`,
  `ShippingDoctorTest.php` and `AddHandlerToShippingsTableMigrationTest.php`
- `tests/Feature/Shipments/` - the shipment lifecycle: unique active line, ShipmentService,
  order status sync, relation managers, bulk Print labels action, label routes, returns
- `tests/Support/FakeShipmentHandler.php` - the fake carrier implementing every capability

They still run against the host application (Stoplast): the `ShippingHandler` contract
type-hints the host's `App\Models\Currency` and the migration alters the host's `shippings`
table. They are wired into the host `Feature` testsuite (`phpunit.xml`), `tests/Pest.php` and
the root `autoload-dev`.

Run from the host:

    php artisan test --compact packages/coreshop-shipping-core/tests

A standalone (Testbench) run is a separate, later step.
