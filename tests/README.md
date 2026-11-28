# Tests for core45/coreshop-shipping-core

The behaviour tests for this package live in the **host** suite, not here, following
`coreshop-payments-core`:

- `tests/Feature/Shipping/Core/ShippingHandlerRegistryTest.php` — the singleton wiring,
  duplicate and malformed keys, unknown and null keys
- `tests/Feature/Shipping/Core/DeliveryPointTest.php` — the snapshot round-trip and
  rejection of malformed input
- `tests/Feature/Shipping/Core/AddHandlerToShippingsTableMigrationTest.php` — the guarded
  migration, both directions

## Why not Testbench here

The `ShippingHandler` contract type-hints the host's `App\Models\Currency` and the
migration alters the host's `shippings` table. Running against the host tests the real
schema. When the package is split into its own repository it will need a dev-dependency on
the host application or a small kernel stub package, and this directory is where that suite
would go.
