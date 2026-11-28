# Tests for core45/coreshop-shipping-core

The behaviour tests for this package live in the **host** suite, not here, following
`coreshop-payments-core`:

- `tests/Feature/Shipping/Core/ShippingHandlerRegistryTest.php` — the singleton wiring,
  duplicate and malformed keys, unknown and null keys
- `tests/Feature/Shipping/Core/DeliveryPointTest.php` — the snapshot round-trip and
  rejection of malformed input
- `tests/Feature/Shipping/Core/AddHandlerToShippingsTableMigrationTest.php` — the guarded
  migration, both directions
- `tests/Feature/Shipping/Core/Shipments/` — the shipment lifecycle (Phase 2b): the
  active-line unique key, ShipmentService (create, retry, idempotent tracking, cancel,
  returns, labels), the D8 order status sync and tracking mail, the Shipments relation
  manager, the bulk Print labels action and the label routes. The fake carrier
  implementing every capability is `tests/Support/Shipping/FakeShipmentHandler.php`.

## Why not Testbench here

The `ShippingHandler` contract type-hints the host's `App\Models\Currency` and the
migration alters the host's `shippings` table. Running against the host tests the real
schema. When the package is split into its own repository it will need a dev-dependency on
the host application or a small kernel stub package, and this directory is where that suite
would go.
