# Install and adopt core45/coreshop-shipping-core

Read this whole file once. Then do the steps in order. Do one step at a time.
Run each command exactly as written. After each command, compare the output with "Expect".

Words used here:
- **doctor** means `php artisan shipping:doctor`.
- **host** means the shop's own code under `app/`, `config/`, `resources/` (the shop that installs the package).
- **anchor** means an exact string. Find it with `grep -rn 'ANCHOR' app resources config`. Never use line numbers.

## Stop conditions

Stop and ask the owner when any of these happens:
- Doctor prints the same failing check id twice after you tried a fix.
- A step needs a change inside `vendor/`. Never edit `vendor/`.
- A migration would drop or rename a column or table.
- `shippings.handler` holds a key that no installed package registers (doctor id `core.handlers_registered`).
- You are on production (`APP_ENV=production`) and a step runs `php artisan migrate`.
- A command prints a PHP error that this file does not mention.

## Step 0: Read-only check

```bash
php artisan shipping:doctor --json
echo "exit=$?"
```

Expect: one JSON object `{"ok": ..., "checks": [...]}` and then `exit=0` or `exit=1`.
If `"ok": true` and `exit=0`: the shop is already installed. Stop. Report "already installed".
If the command is not found (`There are no commands defined in the "shipping" namespace`): go to Composer.

Each check in `checks` has: `id`, `passed`, `severity` (`error` or `warning`), `message`, `file`, `anchor`, `fix`, `install_section`.
Only a failed check with severity `error` makes the exit code 1. A warning never does.
`install_section` names the section of this file that explains the fix. The names are exactly: `Composer`, `Migrations`, `Host adoption`, `Live prices`.

## Composer

1. Check whether the package is required directly (not only in `require-dev`):

```bash
jq -e '.require["core45/coreshop-shipping-core"]' composer.json
echo "exit=$?"
```

Expect when installed: a version string such as `"@dev"` or `"^1.0"`, then `exit=0`. Expect when missing: no output and `exit=1`. Boost ignores packages that are only pulled in as dependencies, so the entry must be in the root `composer.json` `require`.

If `jq` is not installed (`command -v jq` prints nothing), use this instead and read the result by eye: `php -r '$c = json_decode(file_get_contents("composer.json"), true); var_dump($c["require"]["core45/coreshop-shipping-core"] ?? null);'`. Expect a string, not `NULL`.

2. If there is no line, run:

```bash
composer require core45/coreshop-shipping-core
```

Expect: `Package operations` and no error. On a resolution error, stop and report the full message.

3. Confirm Laravel found the service provider:

```bash
php artisan list | grep shipping
```

Expect: a line `shipping:doctor   Check that shipping-core and the registered shipping handlers are installed correctly`. A carrier package adds its own commands (for example `inpost:install`).

## Boost (only if boost.json exists)

1. Check:

```bash
ls boost.json
```

If the file does not exist, skip to Migrations.

2. Add the package and the skill. This command is idempotent (running it twice adds nothing twice) and creates a missing array:

```bash
jq '.packages = ((.packages // []) + ["core45/coreshop-shipping-core"] | unique) | .skills = ((.skills // []) + ["coreshop-shipping-development"] | unique)' boost.json > boost.json.new && mv boost.json.new boost.json
```

   Note: `unique` sorts the two arrays. That is harmless, but the diff will show reordered lines. `jq` also rewrites indentation to 2 spaces; accept it.

   Without `jq`: open `boost.json` and add `"core45/coreshop-shipping-core",` as a new line inside the `"packages": [ ... ]` array and `"coreshop-shipping-development",` inside `"skills": [ ... ]` (create `"skills": []` next to `"packages"` if it is missing). No trailing comma after the last item.

3. Check the result:

```bash
jq -e '(.packages | index("core45/coreshop-shipping-core")) != null and (.skills | index("coreshop-shipping-development")) != null' boost.json
```

Expect: `true`. Anything else (or `jq: error`): the JSON is broken; restore with `git checkout boost.json` only if it was clean before you started, otherwise stop and ask.

4. Run:

```bash
php artisan boost:update
```

Expect: no error. The skill file appears under `.claude/skills/coreshop-shipping-development/` (Claude Code) and `.agents/skills/coreshop-shipping-development/` (Codex and others).

## Migrations

The package loads its own migrations. You never publish them. They add the nullable `shippings.handler` string column with an index, the tables `shipments` and `shipment_events`, and the nullable `order_items.shipment_line_key` string column (the shipment line each order item travels on; see Pair 12).

1. Show what would run:

```bash
php artisan migrate --pretend
```

Expect: `--pretend` prints each pending migration as a header line (the migration file name followed by dots), and under it one indented line per SQL statement, starting with `⇂`. The statements belong to the header line above them. Example:

```
  2026_11_28_000000_add_handler_to_shippings_table ....
  ⇂ alter table `shippings` add `handler` varchar(50) null
  2026_11_28_000003_drop_geo_scoring_tables_and_permissions ....
  ⇂ drop table if exists `geo_score_snapshots`
```

The four package migrations are `add_handler_to_shippings_table`, `create_shipments_table`, `create_shipment_events_table` and `add_shipment_line_key_to_order_items_table`. Other pending migrations of the shop may also be listed. Read the header lines first. A `drop` or `rename` statement under a header that is **not** one of the four: the migration is not from this package. Stop and ask the owner before step 3, because `php artisan migrate` runs every pending migration, not only these four (in the example above it would drop `geo_score_snapshots`). To list only the statements that destroy data, with their headers:

```bash
php artisan migrate --pretend | grep -iE '^\s+[0-9]{4}_[0-9]{2}_[0-9]{2}_|drop |rename '
```

2. If `APP_ENV=production`, stop and ask the owner before step 3.
3. Run:

```bash
php artisan migrate
```

Expect: a line ending in `DONE` for each pending migration, including the four of this package. The handler and line key migrations are guarded with `Schema::hasColumn`, so they are safe on a shop that already has the column.

4. Check:

```bash
php artisan shipping:doctor
```

Expect: `[PASS] core.column`, `[PASS] core.shipments_tables` and `[PASS] core.order_items_line_key` (a warning only when it fails: cash on delivery for multi-parcel orders then falls back to the first parcel). Doctor does not bind any shipping row to a handler. A carrier package does that (for InPost: `php artisan inpost:install`).

Doctor output shape (text mode, one block per check):

```
[FAIL] core.column: The shippings.handler column does not exist.
       file: database/migrations
       anchor: add_handler_to_shippings_table
       fix: Run php artisan migrate (shipping-core loads its migration automatically).
       install: Migrations
...
8 checks: 4 passed, 0 warnings, 4 errors. FAILED
```

## Config

Publish the host config once. It holds the adoption marker and the payment rules.

```bash
php artisan vendor:publish --tag=coreshop-shipping-config
```

Expect: `Copying file [...] to [config/coreshop-shipping.php]`. If the file already exists, the command skips it. Do not use `--force`.

The file is shallow-merged with the package defaults. A key you set replaces the package value whole. For `payment_rules`, restate both inner keys.

## Host adoption

Do this once per shop. It changes host code. Do the pairs in the order below. Doctor checks only some of them (marked "doctor" in the pair). The rest are protected by the host tests; run them in the last step.

Loop:
1. Run `php artisan shipping:doctor`.
2. Take the **first** failed check with `install: Host adoption`.
3. Open its `file`, find its `anchor` with grep, apply the pair below.
4. Run doctor again. Repeat until it exits 0.

Do not edit more than one pair between two doctor runs.

Some pairs need you to find the right file first, because your shop names things differently. Use the grep command given in the pair. If it prints:
- **no hit**: the shop may not have this seam. Skip the edit, note it in your report, and rely on the acceptance check.
- **one hit**: edit that place.
- **several hits**: open each one. Edit every place that builds a list a customer sees or a value a customer can submit (checkout, cart, API). Leave places that only read one known row (a seeder, an import). If you cannot tell which kind a hit is, stop and ask the owner. Never guess.

Every pair ends with an **Accept** line: one command that must pass before you go on. Reference snippets come from the Coreshop reference host. Your shop's code differs: copy the idea, not the text. The test paths in the Accept lines (`tests/Feature/...`) are the reference host's tests; a shop that has no such file writes the equivalent test and runs that.

### Pair 1: legacy locker id (doctor id: core.legacy_constant)

Anchor: `DELIVERY_POINT_SHIPPING_ID`
Change: delete the constant and every comparison of a shipping id with it. Ask the registry instead.

```php
// ShippingQuoteBuilder (inject ShippingHandlerRegistry $handlers)
private function requiresDeliveryPoint(Shipping $shipping): bool
{
    return $this->handlers->get($shipping->handler)?->requiresDeliveryPoint() ?? false;
}
```

Pass `requiresDeliveryPoint` and `handler: $shipping->handler` into each quote line (`ShippingQuoteLine`).
Accept: `grep -rn 'DELIVERY_POINT_SHIPPING_ID' app` prints nothing, and doctor id `core.legacy_constant` is `[PASS]`.

### Pair 2: fail closed on an unknown handler (host test)

Anchor: `class ShippingRateResolver`
Change: a shipping row with a non-null `handler` that the registry does not know gets no rate. Then every offer list hides it and a tampered selection is rejected. A null handler is an ordinary method and stays available.

```php
public function __construct(private readonly ShippingHandlerRegistry $handlers) {}

public function resolve(Shipping $shipping, ?Country $country): ?ResolvedShippingRate
{
    if (!$shipping->active || !$this->hasAvailableHandler($shipping->handler)) {
        return null;
    }
    // ... existing zone and rate lookup
}
```

`hasAvailableHandler($handler)` is true for `null`, and for a key where `$this->handlers->has($handler)`. Use it in every place that lists shipping ids (the Filament order form too, see Pair 11). To find them:

```bash
grep -rn "availableShippingIds\|Shipping::query()" app
```

Apply the several-hits rule above: every hit that feeds a customer-facing list or validates a submitted shipping id needs the check; a bootstrapper or seeder does not.

Accept: `php artisan test --compact tests/Feature/Shipping/ShippingRateResolverTest.php` passes (in your shop: a test where a row with an unknown handler gets no rate, and one where a null handler still gets a rate).

### Pair 3: the session stores {handler, code} (host test)

Anchors: `CheckoutSelectionStore`, `delivery_point_id`
Change: a small DTO holds the choice. The session never stores a point id or a point object. An old `delivery_point_id` in a session must read as "no point" (the customer picks again).

```php
final readonly class DeliveryPointSelection
{
    public static function make(mixed $handler, mixed $code): ?self; // null when malformed
    public static function fromArray(mixed $stored): ?self;          // reads {handler, code} only
    public function toArray(): array;                                // ['handler' => ..., 'code' => ...]
    public function key(): string;                                   // "handler:code"
}
```

`make()` checks the handler against `/^[a-z][a-z0-9_]{0,49}\z/` and caps the code length (the reference host: 64).

Find the session store (a class, not a method) with:

```bash
grep -rn "delivery_point" app/Services app/DTOs
```

Edit the class that writes the checkout choice into the session. Do not edit classes that only read order data.

Accept: `php artisan test --compact tests/Feature/Checkout/DeliveryPointSelectionTest.php` passes. In your shop, a test where a session holding only `delivery_point_id` reads as no point.

### Pair 4: re-resolve the point on every build (host test)

Anchor: `CheckoutSnapshotBuilder`
Change: the snapshot builder turns the stored pair into a `Core45\Shipping\DeliveryPoint` through the registry on every build. A handler that answers for another point than asked counts as no point.

```php
private function resolveDeliveryPoint(?DeliveryPointSelection $selected): ?DeliveryPoint
{
    if (!$selected instanceof DeliveryPointSelection) {
        return null;
    }
    $point = $this->shippingHandlers->get($selected->handler)?->resolvePoint($selected->code);
    if (!$point instanceof DeliveryPoint || $point->handler !== $selected->handler || $point->code !== $selected->code) {
        return null;
    }
    return $point;
}
```

The checkout fingerprint (the `version` that the wallet compares) uses `handler:code` of the re-resolved point, or null. One in-flight wallet payment may mismatch once after deploy. That is expected.
A quote line accepts a point only when `$point->handler` equals the handler of the line's shipping row.

Accept: `php artisan test --compact tests/Feature/Checkout/CheckoutSnapshotBuilderTest.php` passes. In your shop, a test where the registry answers with a point of another handler or code, and the snapshot has no point.

### Pair 5: order data keeps new and legacy keys (host test)

Anchors: `'paczkomat'`, `'delivery_points'` in `OrderCreator`
Change: write the new key `data['delivery_point']` (`DeliveryPoint::toArray()`) and keep the legacy keys that older readers use. Write them only when a line ships to a point.

```php
if ($data->deliveryPoint instanceof DeliveryPoint && $data->requiresDeliveryPoint()) {
    $additionalData['delivery_point'] = $data->deliveryPoint->toArray();
    // Legacy key for old readers, never by class name: the handler says which key and payload.
    $handler = $registry->get($data->deliveryPoint->handler);
    if ($handler instanceof \Core45\Shipping\Contracts\ProvidesLegacyOrderData && ($legacy = $handler->legacyOrderData($data->deliveryPoint)) !== null) {
        $additionalData[$handler->legacyOrderDataKey()] = $legacy; // InPost: 'paczkomat' => ['delivery_point' => row]
    }
}
foreach ($data->shippingQuote->lines as $line) {
    if ($line->kind === ShippingQuoteLine::KIND_SEPARATE && $line->requiresDeliveryPoint && $line->cartKey !== null) {
        $deliveryPoints[$line->cartKey] = [
            'name' => $data->deliveryPoint?->code,
            'address' => $data->formatDeliveryPointAddress(),
            'handler' => $line->handler,
        ];
    }
}
```

The default `OrderDataShipmentLines` reads these keys to build shipment lines. If your order data is shaped differently (check: `grep -n "delivery_point" app/Services/Checkout/OrderCreator.php` finds no `delivery_point` or `delivery_points` key), bind your own `Core45\Shipping\Contracts\ResolvesOrderShipmentLines`.

Accept: the host's order creator test passes (reference host: `tests/Feature/Shipping/OrderCreatorShippingLinesTest.php`), and so does the package test `vendor/core45/coreshop-shipping-core/tests/Feature/Shipments/OrderDataShipmentLinesTest.php` (monorepo: `packages/coreshop-shipping-core/tests/...`).

### Pair 6: Livewire cart state and event (host test)

Anchors: `selectedPoint` in the cart component (here `ShoppingCartV2`), `delivery-point-selected`. Find your cart component (the name differs per shop; if it has no `selectedPoint` yet, add the two properties):

```bash
grep -rln "delivery-point-selected\|DELIVERY_POINT_SELECTED_EVENT" app/Livewire resources/views
```

One component that handles the event is the one to edit. Several: edit the one that owns the checkout totals; stop and ask if two components both own checkout state.
Change: keep only the choice in locked properties. Listen for the picker event with a tolerant signature.

```php
#[Locked]
public ?string $selectedPointHandler = null;

#[Locked]
public ?string $selectedPointCode = null;

#[On(ShippingHandler::DELIVERY_POINT_SELECTED_EVENT)]
public function handleDeliveryPointSelection(mixed $handler = null, mixed $code = null, mixed ...$ignored): void
{
    $selection = DeliveryPointSelection::make($handler, $code);
    $point = $selection instanceof DeliveryPointSelection
        ? $this->shippingHandlers->get($selection->handler)?->resolvePoint($selection->code)
        : null;

    if ($point instanceof DeliveryPoint && $point->handler === $handler) {
        $this->selectedPointHandler = $point->handler;
        $this->selectedPointCode = $point->code;
    } else {
        $this->selectedPointHandler = $this->selectedPointCode = null;
    }
}
```

Why untyped parameters: the browser can dispatch the event itself with any payload, and a typed signature would turn that into a 500. `...$ignored` swallows extra positional keys (mixed payload).
The page renders the point from the snapshot builder, never from a property.

Accept: `php artisan test --compact tests/Feature/Checkout/DeliveryPointSelectionTest.php` passes (it dispatches the event with a forged payload and expects no 500).

### Pair 7: mount the picker dynamically

Anchor: `pickerComponent` in the checkout blade
Change: the handler names its picker component. The blade does not know carriers.

```blade
@if($pointHandler?->pickerComponent())
    <livewire:dynamic-component :is="$pointHandler->pickerComponent()" :key="'delivery-point-picker-'.$pointHandler->key()" />
@endif
```

Use `$pointHandler->label()` for the carrier name in headings.

Since 1.2 the blade also passes two props, so one picker serves every handler of a carrier and can follow the payment choice:

```blade
<livewire:dynamic-component :is="$pointHandler->pickerComponent()" :handler="$pointHandler->key()" :cash-on-delivery="$this->onDeliveryPaymentSelected" :key="'delivery-point-picker-'.$pointHandler->key()" />
```

- `handler`: the handler key (`ShippingHandler::key()`). A carrier with one component per service (such as `apaczka_{service_id}`) needs it to know which service the customer picked. A picker that serves one handler ignores it.
- `cash-on-delivery`: true while the chosen payment method is the on-delivery method of the shipping row (`$this->onDeliveryPaymentSelected` in the reference host; use your shop's equivalent). The picker may then show only points that accept cash on delivery.
- The parent mounts the child once, so a picker must declare `cashOnDelivery` with `#[Reactive]` (as in Pair 8), or a later payment change never reaches it.

Accept: `grep -rn "pickerComponent" resources/views` has a hit, and `php artisan test --compact tests/Feature/Checkout/LockerPaymentSelectionTest.php tests/Feature/Checkout/DeliveryPointSelectionTest.php` passes.

### Pair 8: hide the street address for point delivery

Anchor: `hideAddress` in the customer form component
Change: a generic flag, pushed down from the parent. It needs `#[Reactive]` because the parent mounts the child once.

```php
#[Reactive]
public bool $hideAddress = false;
```

```blade
<livewire:front.checkout.customer-form :hide-address="$this->shippingQuote->hidesAddress()" />
```

Accept: `php artisan test --compact tests/Feature/Checkout/DeliveryPointSelectionTest.php --filter=hides_the_address` passes (test `test_the_customer_form_hides_the_address_for_a_pickup_point`). If the filter matches nothing in your shop, run the whole file.

### Pair 9: payment rules (host test)

See the Payment rules section. Anchor: `PaymentRules`. The checkout offers payment methods through the rules. The wallet intent and the wallet completer call the same `allows()` check before charging.

```php
if (!$this->paymentRules->allows(PaymentMethodId::Stripe->value, $snapshot)) {
    // reject the wallet payment
}
```

Find the wallet classes with `grep -rln "allows(\|PaymentRules" app` and edit every class that starts or completes a wallet payment. Several hits: edit each that charges; a class that only lists methods already uses the rules.

Accept: `php artisan test --compact tests/Feature/Checkout/PaymentRulesTest.php tests/Feature/Checkout/WalletOrderCompleterTest.php` passes, and doctor id `core.payment_rules` is `[PASS]`.

### Pair 10: Filament shipping form (host test)

Anchor: `class ShippingForm`, and `'handler'` in `Shipping::$fillable`
Change: add `handler` to `Shipping::$fillable`. Add a select fed from the registry. Warn when the row holds an unknown key.

```php
Select::make('handler')
    ->options(fn (): array => self::handlerOptions())
    ->placeholder(__('None (ordinary method)'))
    ->rule(fn (): In => Rule::in(array_keys(self::handlerOptions()))),

private static function handlerOptions(): array
{
    return array_map(
        fn (ShippingHandler $handler): string => $handler->label(),
        app(ShippingHandlerRegistry::class)->all(),
    );
}
```

Accept: `grep -n "'handler'" app/Models/Shipping.php` has a hit, and `php artisan tinker --execute 'echo in_array("handler", (new App\Models\Shipping)->getFillable()) ? "yes" : "no";'` prints `yes`. The reference host has no dedicated test for this; if you add one, test that saving an unknown key is rejected.

### Pair 11: Filament order form filter

Anchor: `hasAvailableHandler` in `OrderForm`
Change: the admin's shipping select on an order lists only rows whose handler is installed.

```php
|| $resolver->hasAvailableHandler($shipping->handler)
```

Accept: `grep -rn "hasAvailableHandler" app/Filament` has a hit in the file that lists shipping rows on the order form (find it with `grep -rn "Shipping::query()" app/Filament`).

### Pair 12: order items record their shipment line (host test)

Anchor: `class OrderCreator` (find it with `grep -rln "class OrderCreator" app`), the places that create `OrderItem` rows for products, shipping lines and rewards.
Change: write `order_items.shipment_line_key` on every order item, so the order's cash on delivery is split per parcel (`ShipmentService::cashOnDeliveryShare()`). The key must equal the line key `OrderDataShipmentLines::lines()` gives the parcel:

- a product in the bulk parcel, a physical reward and the bulk shipping item: `'bulk'` (`OrderShipmentLine::BULK`);
- a separately shipped product and its own shipping item: the product's cart key (the key of `data['delivery_points']` for a separate locker line);
- a virtual product or reward: `null`.

```php
private function productShipmentLineKey(CartItemData $item, ShippingQuote $quote): ?string
{
    if ($item->isVirtual) {
        return null;
    }

    if (in_array($item->cartKey, array_map(strval(...), $quote->separateKeys), true)) {
        return $item->cartKey;
    }

    return in_array($item->cartKey, array_map(strval(...), $quote->bulkKeys), true) ? OrderShipmentLine::BULK : null;
}

// shipping item of a quote line
$orderItem->shipment_line_key = $isBulk ? OrderShipmentLine::BULK : $line->cartKey;
```

Add `@property string|null $shipment_line_key` to the `OrderItem` model (and the column to `$fillable` if the model uses it). A separately shipped product still gets its cart key when its line ships without a carrier package (an ordinary courier row, no `data['delivery_points']` entry): `OrderDataShipmentLines::lines()` builds no line for it, so its value is collected by the carrier line (the bulk line when it collects, else the first collecting line). Orders placed before this pair have no keys: they keep the old rule (the first collecting parcel collects the whole total) and the admin panel keeps its "collects nothing" warning on them.

Accept: a host test places an order with a bulk product, a separately shipped product, a physical reward and a virtual product, and asserts that every product and shipping order item stores the key above, and that the keys of the shipping items equal the keys of `app(ResolvesOrderShipmentLines::class)->lines($order)` for the lines that ship with a handler (reference host: `php artisan test --compact tests/Feature/Shipping/OrderCreatorShippingLinesTest.php`).

### Pair 13: the adoption marker (doctor id: host.adoption.marker)

Anchor: `'adopted'` in `config/coreshop-shipping.php`
Change: set the value to the contract version doctor names in its message (now `1`). Do this last, after pairs 1 to 12 and 14 to 17 pass the host tests.

```php
'adopted' => 1,
```

Accept: doctor id `host.adoption.marker` is `[PASS]`.

### Pair 14: live prices (host test)

Skip this pair if no carrier package installed in the shop implements `QuotesShippingPrices` (see Live prices). Without one, nothing changes.

Anchors: `ShippingRateResolver` and `describeMethods`
Change: the rate resolver gains a live variant, and the quote line and the option list both price through it, so the customer never sees one price in the list and another on the line.

1. `LiveShippingPrices` (a `scoped` service, bound in a provider such as `ShippingQuoteServiceProvider`, so the resolver and the quote builder share one memo per request) asks the handler and converts the answer to the **main** currency, because host lines are priced in it. It caches a quote for 600 seconds and a null or failed quote for 60 seconds, keyed by row and request fingerprint (`checkout.live-price.{shippingId}.{fingerprint}`, default cache store). Every `Throwable` gives null and is logged without the request or the exception message.
2. `ShippingRateResolver::resolveLive(Shipping, ?Country, ShippingPriceContext)` returns the zone rate unless a live quote exists. The zone rate stays the gate: no zone rate for the country means the row is not offered, whatever the carrier would charge. A live price keeps the zone's free-shipping policy, tax and delivery time. In net-prices mode (`system-settings.gross-prices` false) the net is derived from the gross quote.
3. `ShippingPriceContext` carries what the request needs from one shipping group (the bulk group, or one separate item), built once per quote by the quote builder:

```php
new ShippingPriceContext(
    parcels: [$shipping->id => [/* Parcel, ... */]], // only rows whose handler quotes have an entry
    goodsValue: 12345,                                // gross, minor units of the main currency
    postcode: '00-001',
    city: 'Warszawa',
    pointCode: 'WAW01M',                              // chosen delivery point, or null
    pointHandler: 'apaczka_21',                       // the handler that resolved pointCode
);
```

   The point is sent only to rows bound to `pointHandler`. The request is always prepaid (`cashOnDeliveryAmount: null`): the quote builder never sees the payment method, so the shop absorbs any carrier cash-on-delivery fee.
4. `ShippingCalculator::describeMethods(Collection, ?Country, int, ?ShippingPriceContext)` takes the same context and prices every offered row through `resolveLive()`. Pass the context from every caller that lists methods (cart, separate lines, selector).
5. `ShippingQuoteLine` gains `liveQuote` and `liveFingerprint` (the lock in Pair 15) and the resolved rate carries `quotedAt`.

Fallback rules (the same as in Live prices): a null quote, a handler timeout or exception, a quote currency without a usable exchange rate, or a row without a zone rate for the country never block checkout. The first three give the zone rate unchanged; the last hides the row.

Accept: `php artisan test --compact tests/Feature/Checkout/LiveShippingPriceTest.php` passes (it covers the option list matching the line in both price modes, and every fallback).

### Pair 15: price lock (host test)

Anchor: `staleQuote`
Change: the price the customer was shown is the price they pay for as long as the quote cache lives, even after `cache:clear`. After that, a moved carrier price is refused with both amounts instead of being charged silently.

1. `LiveShippingPrices::lock(int $shippingId, string $fingerprint, ShippingPriceQuote $quote)` seeds the memo with the shown quote when it is younger than 600 seconds and in the main currency. The quote keeps its own `quotedAt`, so a lock is never extended.
2. `ShippingQuoteBuilder::build()` and `buildFresh()` take an optional last parameter `?ShippingQuote $lockedQuote`. Every line of it with a `liveQuote` and a `liveFingerprint` is locked before the fresh build. `buildFresh()` clears the quote builder's own memos but never the live-price cache.
3. `CheckoutSnapshotBuilder` stores each live line's quote (`gross_amount`, `currency`, `quoted_at`) in the snapshot, so the card, wallet intent and wallet capture paths lock the same quote.
4. `OrderCreator` rebuilds the quote at the final boundary and passes the shown quote as `$lockedQuote`. When the version differs and a line was priced live, it throws `ShippingUnavailableException::shippingPriceChanged($expected, $fresh)` (which carries `previousShippingGross` and `currentShippingGross`) only when **both** hold: the shipping gross total (`grossTotal`) differs, and at least one line of either quote was priced live (`OrderCreator::livePriceMoved()`). Any other version difference (a changed destination, point, cart or method, or a changed zone rate with the same gross total) throws `staleQuote()`, the generic "cart changed" refusal.
5. The checkout component catches `shippingPriceChanged` and shows a notice with both amounts; the customer confirms the new price by paying again. It also refuses once when the last render showed no complete shipping quote but the click request completed one (a deferred update or a queued event): the price was never shown, so it is shown now for the customer to confirm. A price refusal names a voucher dropped in the same click. A wallet capture that hits it is refunded with `SNAPSHOT_MISMATCH` and creates no order.

Accept: `php artisan test --compact tests/Feature/Checkout/LiveShippingPriceLockTest.php` passes.

### Pair 16: per-point cash on delivery (host test)

Anchor: `allowsCashOnDelivery`
Change: a carrier whose pickup points differ in cash-on-delivery support stores `meta['cash_on_delivery']` on the `DeliveryPoint`. `DeliveryPoint::allowsCashOnDelivery()` is false only when that flag is `false`, `0` or `'0'`; an absent key or any other value allows it. The payment rules then refuse on-delivery payment for a point that says no:

```php
public function onDeliveryRefusal(CheckoutSnapshot $snapshot): ?string
{
    // ... the ruled handler key and the on-delivery id for it
    if ($point instanceof DeliveryPoint && !$point->allowsCashOnDelivery()
        && $this->handlers->get($ruledKey)?->requiresDeliveryPoint() === true) {
        return self::REFUSAL_POINT_NO_COD;
    }

    return null;
}
```

`allows()` returns false when `onDeliveryRefusal()` is not null, and the checkout shows the refusal notice next to the payment choice. The refusal applies only when the ruled handler requires a point and an on-delivery id is configured for it, so door delivery and rows without an on-delivery id are not affected.

Accept: `php artisan test --compact tests/Feature/Checkout/PaymentRulesApaczkaTest.php` passes (the whole file: it covers a point that refuses and a point without the flag).

### Pair 17: wildcard on-delivery mapping (host test)

Anchor: `on_delivery_by_handler`
Change: one carrier package may register many handler keys (`apaczka_{service_id}`). Map them with a wildcard instead of one entry per key, and give the on-delivery id per delivery kind:

```php
'payment_rules' => [
    'on_delivery_payment_ids' => [2, 10, 11],
    'on_delivery_by_handler' => [
        '_no_handler' => 2,
        'inpost_locker' => 10,
        'apaczka_*' => ['door' => 2, 'point' => 11],
    ],
],
```

- A wildcard key is a handler key prefix ending in an underscore, then a star (`/^[a-z][a-z0-9_]*_\*\z/`). `_no_handler` never matches by wildcard.
- An exact key beats a wildcard; the longest wildcard prefix beats a shorter one.
- A value is a payment id, or `['door' => id, 'point' => id]` with exactly those two keys: the handler's `requiresDeliveryPoint()` picks the one that applies.
- Every id used must also be listed in `on_delivery_payment_ids`. Doctor id `core.payment_rules` fails on an invalid wildcard, a bad value shape or an unlisted id.
- Shipping-core reads the map through `Core45\Shipping\OnDeliveryPaymentMap`, so `ShipmentService::collectsOnDelivery()` and the doctor agree with the checkout. Read it the same way in the host (`PaymentRules` does); never read the array key directly.

Accept: `php artisan test --compact tests/Feature/Checkout/PaymentRulesApaczkaTest.php --filter="wildcard"` passes, and doctor id `core.payment_rules` is `[PASS]`.

### Doctor checks without a handler (carrier packages)

`shipping:doctor` runs a handler's `diagnose()` only for registered handlers, so a check that must run even when no handler is bound goes in a class implementing `Core45\Shipping\Contracts\ProvidesDoctorChecks`. A carrier package registers it from `boot()`:

```php
app(\Core45\Shipping\Doctor\DoctorCheckProviders::class)->add(MyCarrierDoctor::class);
```

Each provider is resolved on its own, so a provider that cannot be built never hides the others, and exception messages are never echoed. Provider checks run after the core checks and before the handlers' `diagnose()`. Ids must be unique (`core.duplicate_ids`). The host does nothing here.

### Last step of adoption: verify

```bash
php artisan shipping:doctor
echo "exit=$?"
php artisan test --compact --filter=Shipping
```

Expect: doctor ends with `N checks: N passed, 0 warnings, 0 errors. OK` and `exit=0`. Tests: all green. If a test named for checkout fails, fix the host code, not the test. Do not run the full suite; ask the owner to run it.

## Structured alternative address

A customer who ships to an address other than their own enters **street, postcode and city** as three fields, not one free-text line: carriers quote and print labels from them. A shop with no alternative delivery address still adds the three nullable order columns (Convert step 1) when a carrier package requires them: the Apaczka package does, unconditionally.

- Order columns (all nullable): `shipping_street` string(255), `shipping_postal_code` string(20), `shipping_city` string(255). `orders.shipping_address` is still written, composed from the three trimmed parts, so readers of the old column keep working; an order placed before the columns exist keeps its free text and null columns.
- The session entry holds `is_alternative`, `street`, `postcode`, `city` and `country_id` (`ShippingDestinationStore`). An entry written by the old free-text field has none of the three parts, so the destination is **incomplete**: the customer is asked for street, postcode and city, with no 500 and no empty receiver. The postcode and the city are part of the quote version, so changing either rebuilds the snapshot and the live price.
- Livewire: `$alternativeShippingStreet`, `$alternativeShippingPostcode`, `$alternativeShippingCity`. A transitional property `$alternativeShippingAddress` stays only so checkout tabs opened before the deploy keep working; remove it one release after the deploy (it is marked in the code).
- Carrier code reads the three parts from the order, never by parsing `shipping_address`.

### Detect

Run these in the host before anything else. Skip the conversion only when every check says "already structured".

```bash
grep -rn "alternativeShippingAddress\|alternative_address\|alternativeAddress" app resources/views
grep -rn "shipping_address" app resources/views database/migrations
php artisan db:table orders | grep -E "shipping_(street|postal_code|city)"
```

- **Already structured:** `db:table orders` lists all three columns, the checkout component has three inputs (street, postcode, city) and no single alternative-address input, and `ShippingDestinationStore` writes `street`, `postcode` and `city`.
- **Free text:** one input or Livewire property holds the whole alternative address (here it was `$alternativeShippingAddress`), the orders table lacks the columns, and the session or the order stores one string. Any one of these means convert.
- A shop with no alternative-address field at all: add the three nullable columns anyway (Convert step 1 only) when a carrier package requires them (core45/coreshop-apaczka does), and skip the other Convert steps.

Carrier packages depend on this: the Apaczka package's doctor check `apaczka.host.structured_address` (severity error, install section `Structured alternative address` of that package's INSTALL.md) fails while the columns are missing and while new alternative-address orders are still written without `shipping_street`, and the carrier package refuses to create a shipment for an order that lacks street, postcode or city, because it cannot print a label from a free-text line.

### Convert

Never parse the old free-text line into parts: a guess sends parcels to the wrong place. Treat it as incomplete and ask the customer again. Reference implementation: the Coreshop reference host (a `StructuredAlternativeAddressTest` and an address form that writes `shipping_street`, `shipping_postcode`, `shipping_city`). Do the steps in order:

1. Migration: add the three nullable columns after `shipping_address` (`database/migrations/2026_12_01_000000_add_structured_shipping_address_to_orders_table.php`), add them to the Order model's `$fillable` and docblock, run `php artisan migrate`.
2. `ShippingDestination` (`app/DTOs/Checkout/ShippingDestination.php`): add `alternativePostcode` and `alternativeCity` as new trailing parameters with null defaults, so existing constructor calls keep compiling. A destination is complete only when all three parts are non-empty after trimming.
3. `ShippingDestinationStore` (`app/Services/Checkout/ShippingDestinationStore.php`): write the session keys `is_alternative`, `street`, `postcode`, `city`, `country_id`, and the whole entry at once so a legacy `address` key does not survive. Bound each field to the column length. An entry holding only the old `address` key reads as an incomplete destination.
4. Checkout component (`app/Livewire/Front/Checkout/ShoppingCartV2.php` and its blade): replace the one input with three, `$alternativeShippingStreet`, `$alternativeShippingPostcode`, `$alternativeShippingCity`, and make the postcode and city part of the quote version. Keep the old property `$alternativeShippingAddress` and its `updatedAlternativeShippingAddress()` hook for one release only, so tabs opened before the deploy keep working; mark it with a removal date.
5. `OrderCreator::buildOrderData()` (`app/Services/Checkout/OrderCreator.php`): write `shipping_street`, `shipping_postal_code`, `shipping_city` from the destination, and keep `shipping_address` as the composed line of the trimmed parts (`CheckoutData::getShippingAddress()`).
6. Filament: show and edit the three fields in `app/Filament/Resources/Orders/Schemas/OrderForm.php` and `OrderInfolist.php`. Run `vendor/bin/filacheck <paths> --fix` on them.
7. Lang keys ("Delivery street", "Delivery postcode", "Delivery city" and the new input labels and errors) in `lang/{locale}.json` for every locale active in `config/laravellocalization.php`, plus `en`.
8. Write the acceptance test (the reference host's is `tests/Feature/Checkout/StructuredAlternativeAddressTest.php`). Cases to cover: incomplete until all three parts exist, the order stores the columns and the composed line, a session written by the old free-text field is incomplete, a pre-deploy tab still works, an order placed before the columns keeps its free text.

Accept: `php artisan test --compact tests/Feature/Checkout/StructuredAlternativeAddressTest.php` passes.

## Payment rules

Payment is not tied to the shipping row. A handler says whether cash on delivery is possible. The config says which payment method means "pay on delivery" for which handler. Prepaid methods are always allowed.

In `config/coreshop-shipping.php`:

```php
'payment_rules' => [
    // Payment method ids that mean "pay when the parcel is collected".
    'on_delivery_payment_ids' => [2, 10],
    // Which on-delivery id belongs to which handler key.
    'on_delivery_by_handler' => [
        '_no_handler' => 2,     // ordinary courier row: cash on delivery
        'inpost_locker' => 10,  // pay at the locker
    ],
],
```

Rules:
- `_no_handler` is the key for a shipping row whose `handler` is null. PHP arrays cannot hold a null key, so this string stands in. Real handler keys never start with an underscore.
- Every id in `on_delivery_by_handler` must also be listed in `on_delivery_payment_ids`. Doctor id `core.payment_rules` fails otherwise.
- Every key except `_no_handler` must be a registered handler. Doctor id `core.payment_rules.handlers` warns otherwise (warning only).
- The ids are plain integers. Use the ids of your shop's payment methods table. Never copy 2 and 10 without checking.
- On-delivery is offered only when the handler has `supportsCashOnDelivery()` true and `maxCashOnDeliveryAmount(Currency)` is not null and the order total is within it. Null means "not available", never "no limit".
- A host config file replaces `payment_rules` whole. Restate both inner keys.

What the host's checkout must do with the rules (reference host: `App\Services\Checkout\PaymentRules`):
- Nothing is forced. The rules only say yes or no: the cart lists the allowed methods, and checkout and the wallet completer refuse anything else before an order exists.
- A method that is not on-delivery (online, prepaid, wallets) is always allowed.
- An on-delivery method is allowed only when it is the one configured for the **bulk line's** handler key, the handler supports cash on delivery, has a limit in the charge currency, and the charge is at or below it. Anything unknown fails closed. When the chosen point refuses cash on delivery (`DeliveryPoint::allowsCashOnDelivery()`), no on-delivery method is offered.
- With a bulk line, a separate line never changes payment. Without one, the handler keys of all physical separate lines are used: all equal means that key is ruled normally; different keys mean no on-delivery method is offered. A cart with no physical line (virtual only) is offered no on-delivery method either, because there is no parcel to collect on. A physical cart whose shipping is not chosen yet is ruled like `_no_handler`.

### Cash on delivery across parcels

- Only a line whose handler's on-delivery method (`payment_rules.on_delivery_by_handler`) equals the order's payment method collects, and only for an unpaid order (`ShipmentService::collectsOnDelivery(Order, OrderShipmentLine)`). A cash on delivery amount above zero is refused (create, retry, adopt) for a line that does not collect, for example a paid order.
- `reservedCashOnDelivery(Order, ?int $exceptShipmentId)` is the COD of the order's outbound parcels that still collect or may: every status except Cancelled and Returned (delivered ones count, a returned parcel collected nothing). A Failed parcel counts only while it carries an unresolved conflicting carrier id (`meta['conflicting_external_id']`, not yet adopted or ignored), because that parcel may be live at the carrier. `remainingCashOnDelivery()` is the order total minus that sum.
- Only parcels in the order currency are summed. While a parcel in another currency exists (`hasCashOnDeliveryInOtherCurrency()`), cash on delivery is refused.
- `suggestedCashOnDelivery(Order, OrderShipmentLine)` proposes the Create form default. **Split per line** when the order's items record their line (`order_items.shipment_line_key`, written by the host `OrderCreator`, see Pair 12; `splitsCashOnDeliveryByLine()`): the payable total (after the voucher and points discounts) is split by the gross value of the goods and shipping each line carries, largest remainder first, so the shares add up to the total to the minor unit (`cashOnDeliveryShare()`). Value no collecting line carries (virtual items, a line that does not collect, a line without a shipment handler) goes to the bulk line when it collects, else to the first collecting line, so no goods ship unpaid. Each parcel proposes its own share, capped at what is left to collect; the last collecting parcel still to be created proposes its share plus what the other parcels collect below theirs (capped at what is left); a Returned parcel's share is forfeited (it still holds its line); a cancelled or failed parcel frees its share. A separately shipped product whose line has no shipment handler (no `data['delivery_points']` entry, e.g. a pallet courier without a carrier package) is not a shipment line: its value is collected by the carrier line. **Older orders** (no item has a key) keep the old rule: the whole remainder goes to the first collecting parcel, and a separate line gets nothing only while the bulk line collects on delivery, can be shipped and has never shipped (`hasEverShipped()`, any status); once the bulk line has shipped, even if that parcel was cancelled or failed, the separate line gets the remainder. **Breaking for outside callers:** the old signature is gone, pass the order and the line.
- create, retry and adopt refuse an amount above what is left, checked under the order's row lock, so two parcels created at once cannot both take the remainder. Adopt rewrites the stored options with what it took over, and retry writes the amount columns (`cod_amount`, `currency`) it sends.
- **Older orders** (placed before the host wrote `shipment_line_key`, or on a shop without the column; doctor id `core.order_items_line_key` warns): later collecting parcels default to 0. The shipments table shows a Cash on delivery column with a warning on a parcel that collects nothing (on a split order only when the parcel's own share is above 0), a heading warning when parcels collect less than the order total, and a warning when parcels not yet delivered still collect on an order that is now paid. The admin can type an amount in the Create form to split the total.
- **Checkout:** a cart shipped only to lockers keeps payment hidden until a locker is chosen.

### Order deletion

 `shipments.order_id` is nullable and set to null when an order is force-deleted: shipments and events stay as the carrier audit trail (and the record of any COD), occupy no line, appear on no order page and their label download is refused. A soft-deleted order cancels nothing at the carrier.

### Notes

 `shipments.note` holds neutral information (a return that expired unused, instructions mail pending). The relation manager shows it in grey under the status badge. The Error column is for failures only.

## Shipments

Skip this section if the shop does not ship through a carrier package that implements shipment capabilities.

1. Order page: register the relation manager.

Anchor: `getRelations` in `OrderResource`

```php
use Core45\Shipping\Filament\RelationManagers\ShipmentsRelationManager;

public static function getRelations(): array
{
    return [
        // ... existing managers
        ShipmentsRelationManager::class,
    ];
}
```

2. Orders table: register the bulk action.

Anchor: `BulkActionGroup::make` in the orders table class

```php
use Core45\Shipping\Filament\Actions\PrintShipmentLabelsBulkAction;

BulkActionGroup::make([
    // ... existing bulk actions
    PrintShipmentLabelsBulkAction::make(),
]),
```

3. Permissions. The package adds no permission names. `ShipmentPolicy` asks the host Order policy: `viewAny` and `view` need `ViewAny:Order` and `View:Order`. Create, retry, refresh, cancel, return and label download need the Order policy's `update` ability (Filament actions call `can('update', $shipment)`, `ShipmentPolicy` delegates to it; in a Filament Shield shop that is `Update:Order`, elsewhere the shop's own name). Check with:

```bash
grep -rn 'Update:Order' app database | head
```

4. Label routes. Check:

```bash
php artisan route:list --name=coreshop-shipping
```

Expect two routes under `admin/coreshop-shipping`: `coreshop-shipping.labels.bulk` (GET `.../labels`) and `coreshop-shipping.shipments.label` (GET `.../shipments/{shipment}/label`).

5. Order status sync. By default a confirmed shipment sets the order to SHIPPED and mails the tracking link once per shipment. An all-delivered order becomes DELIVERED. The order status is never moved backwards. To switch it off for one shop, set the system setting `shipping.order_status_sync` to `0`. The setting wins over `order_status_sync` in `config/coreshop-shipping.php`. Do not set both.

## Live prices

A handler may price a shipping method live from the carrier by implementing the optional capability `Core45\Shipping\Contracts\Capabilities\QuotesShippingPrices`. Handlers without it keep using the shop's zone rates, so nothing changes for them.

- `quoteShipping(ShippingPriceRequest $request): ?ShippingPriceQuote` returns the carrier's gross price, or `null` when it cannot quote now. It must enforce its own short timeout.
- `quoteSelfTestRequest(): ?ShippingPriceRequest` returns a request flagged `selfTest` that the doctor quotes, or `null` when no self-test is possible (the doctor then skips the quote call).

Fallback rules, all of them ending in the zone rate (the host adoption is Pair 14):

| Situation | Result |
|---|---|
| The handler returns `null` | Zone rate. The miss is cached for 60 seconds, so the carrier is not asked again in that window. |
| The handler times out or throws | Zone rate. Logged with the row, the handler key and the exception class only. |
| The quote's currency has no exchange rate, or the conversion fails | Zone rate. |
| The row has no zone rate for the country | The row is not offered at all. A live price never creates a method the zone does not allow. |

A failed quote never blocks checkout. A handler must enforce its own short timeout; the checkout does not wait longer for it. Quotes are cached 600 seconds and shown prices are locked for that time (Pair 15).

`php artisan shipping:doctor` reports one `core.quote.{handlerKey}` check per quoting handler. A failing check is a warning only.

## Recovery

| Symptom | Cause | Fix |
|---|---|---|
| `shipping:doctor` says `The database could not be queried` (id `core.database`) | DB not reachable or migrations missing | Check `DB_*` in `.env`. Then see Migrations. |
| `core.column` fails after `migrate` | The migration did not run on this database | Run `php artisan migrate:status` and look for `add_handler_to_shippings_table`. Stop if it is missing; report. |
| `core.quote.<key>` warns (Live prices) | The handler's self-test quote returned null, threw, or its self-test request was not flagged `selfTest` | Check the carrier credentials and connection. Until it answers, checkout uses the zone rates, so nothing is blocked. See Live prices. |
| `core.handlers_registered` fails | A row holds a handler key that no package registers | Install the carrier package. Or ask the owner before setting `shippings.handler` to null. Never clear it yourself. |
| A carrier's handler is missing from `all()` | The carrier provider calls `extend()` in `register()` | It must call it in `boot()`. Report to the carrier package owner. |
| Doctor id `core.duplicate_ids` | Two checks share an id | Report which handler. Do not rename ids in `vendor/`. |
| Doctor id `handler.<key>.diagnose` | The handler's `diagnose()` threw | Read the message. It is the carrier package's problem. |
| A customer sees no locker method | The row's handler is not registered (fail closed) | Same as `core.handlers_registered`. |
| Customer had to choose the point again after deploy | Old session held `delivery_point_id` | Expected. No action. |
| A shipment is stuck without a carrier id | The carrier call ended without an answer | 10 minutes (`ShipmentService::STUCK_AFTER_MINUTES`) after the error or the last attempt, the admin Retry action works. Retry is idempotent, and one click claims the row, so a second click stops. |
| A Failed shipment is retried | The admin pressed Retry on a row the carrier rejected | The row's old carrier id moves to `meta['previous_external_ids']` and is never adopted again. A shipment that is already final is never failed. |
| A shipment turned Failed after it was created | The carrier reported a rejection later (webhook or poll) | Carrier packages call `ShipmentService::markFailed()`. Read the `error` on the shipment, fix the cause, then Retry. A stale answer cannot do this: `applyTracking()` and `markFailed()` take an optional `expectedExternalId` and change nothing when the row points at another parcel by now (after a Retry). |
| A Failed shipment shows Adopt and Ignore actions | The carrier already has a parcel with this reference but other data (`meta['conflicting_external_id']`); the handler implements `AdoptsExistingShipments` | Adopt only if that parcel is the right one: the row takes over its point, size and amounts and no new parcel is created. Ignore moves the id to `meta['previous_external_ids']`, then Retry creates a new parcel. Both need the Order policy's `update` ability (`Update:Order` in a Shield shop). Ask the owner if unsure. |
| A queued carrier job gave up after one failure | The handler threw a refusal, not a transient failure | `ShipmentOperationFailed::$transient` is true only for unreachable, timeout and 5xx; jobs may retry those with backoff and drop the rest. |
| A return of unknown outcome shows Retry and Enter existing return id | The create call ended without an answer; the handler implements `ReconcilesReturns` | Retry needs the "I checked the carrier panel" checkbox; look for the references the dialog names. If the return is in the panel, use Enter existing return id (the carrier reads it, nothing is registered twice). Both share the 10 minute window, so one in flight closes the other. |
| A return never used stays open | Its `meta.return_expires_at` passed | It stops blocking a new return at once; `shipping:expire-returns` (daily 04:40, `withoutOverlapping`, `onOneServer`) sets it to Cancelled locally (the carrier is not called). Check with `php artisan schedule:list \| grep -i return`. |
| A pickup order shows no result or a claim stays on the shipments | The carrier answered nothing to `OrdersPickups::orderPickup()` | The claim is kept on purpose until an admin has checked the carrier's own panel. Never release it from code. Ask the owner. |
| Rolling back the install | | `php artisan migrate:rollback --step=3` only on a copy of the database, after the owner agrees. Remove host edits in reverse order of the pairs. The tables hold shipment history: never drop them without a backup. |
