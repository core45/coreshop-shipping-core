{{-- Guideline for core45/coreshop-shipping-core. Short on purpose: the procedure lives in INSTALL.md. --}}

## Coreshop Shipping Core

- `core45/coreshop-shipping-core` holds the `ShippingHandler` contract, the `ShippingHandlerRegistry`, the `DeliveryPoint` snapshot, the `shippings.handler` column, the carrier-neutral shipment lifecycle (shipments, labels, tracking, returns) and `php artisan shipping:doctor`.
- To install, adopt or configure it, read `vendor/core45/coreshop-shipping-core/INSTALL.md` first and follow it step by step.
- Never edit files under `vendor/`. Host code changes go in `app/`, `config/` and `resources/`.
- A shipping method that needs code is a `shippings` row with a `handler` key. A row without a handler is an ordinary method priced by zones. An unknown handler key fails closed.
- Sessions store only `{handler, code}` of a delivery point. Always re-resolve it through the registry.
- A handler may price its method live by implementing `QuotesShippingPrices` (zone rate stays the fallback). `payment_rules.on_delivery_by_handler` accepts a wildcard key such as `apaczka_*` with `['door' => id, 'point' => id]`; read it through `OnDeliveryPaymentMap`.
- Done means `php artisan shipping:doctor` exits 0.
- Activate the `coreshop-shipping-development` skill when writing a new carrier package, a handler, a capability or a doctor check.
