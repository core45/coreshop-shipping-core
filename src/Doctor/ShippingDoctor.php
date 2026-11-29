<?php

declare(strict_types=1);

namespace Core45\Shipping\Doctor;

use ArrayIterator;
use Core45\Shipping\Contracts\Capabilities\QuotesShippingPrices;
use Core45\Shipping\Contracts\ProvidesDoctorChecks;
use Core45\Shipping\OnDeliveryPaymentMap;
use Core45\Shipping\ShippingHandlerRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iterator;
use IteratorAggregate;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;
use UnexpectedValueException;

/**
 * Builds the checks shown by shipping:doctor: the core checks first, then the tagged
 * ProvidesDoctorChecks sources, then each registered handler's diagnose() in registration order.
 */
final readonly class ShippingDoctor
{
    public const string CHECKS_TAG = 'coreshop-shipping.doctor-checks';

    private const string LEGACY_CONSTANT = 'DELIVERY_POINT_SHIPPING_ID';

    private const string INSTALL_ADOPTION = 'Host adoption';

    private const int MAX_LISTED = 20;

    /** @var list<string> */
    private const array SHIPMENT_TABLES = ['shipments', 'shipment_events'];

    /**
     * @param  string|null  $legacyScanPath  Directory scanned for the legacy constant; defaults to base_path('app').
     * @param  iterable<ProvidesDoctorChecks>  $checkProviders  Sources tagged with CHECKS_TAG; they run without any handler registered.
     */
    public function __construct(
        private ShippingHandlerRegistry $registry,
        private ?string $legacyScanPath = null,
        private iterable $checkProviders = [],
    ) {}

    /**
     * @return list<DoctorCheck>
     */
    public function run(): array
    {
        try {
            $databaseChecks = [$this->columnCheck(), $this->handlersRegisteredCheck(), $this->shipmentsTablesCheck(), $this->orderItemsLineKeyCheck()];
        } catch (Throwable $exception) {
            $databaseChecks = [new DoctorCheck(
                id: 'core.database',
                passed: false,
                severity: DoctorSeverity::Error,
                message: 'The database could not be queried: '.$this->describe($exception),
                fix: 'Check the database connection (DB_* in .env) and run php artisan migrate.',
                installSection: 'Migrations',
            )];
        }

        $checks = [
            ...$databaseChecks,
            $this->legacyConstantCheck(),
            $this->adoptionMarkerCheck(),
            ...$this->paymentRuleChecks(),
            ...$this->quoteSelfTestChecks(),
        ];

        array_push($checks, ...$this->providerChecks());

        foreach ($this->registry->all() as $key => $handler) {
            try {
                foreach ($this->validatedChecks($handler->diagnose(), 'diagnose()') as $check) {
                    $checks[] = $check;
                }
            } catch (Throwable $exception) {
                $checks[] = new DoctorCheck(
                    id: 'handler.'.$key.'.diagnose',
                    passed: false,
                    severity: DoctorSeverity::Error,
                    message: "diagnose() of handler '{$key}' threw ".class_basename($exception).'.',
                );
            }
        }

        $duplicates = array_keys(array_filter(array_count_values(array_map(static fn (DoctorCheck $check): string => $check->id, $checks)), static fn (int $count): bool => $count > 1));

        if ($duplicates !== []) {
            $checks[] = new DoctorCheck(
                id: 'core.duplicate_ids',
                passed: false,
                severity: DoctorSeverity::Warning,
                message: 'Duplicate check ids: '.implode(', ', array_map(strval(...), $duplicates)).'.',
                fix: 'Give every handler check a unique id, prefixed with the handler key.',
            );
        }

        return $checks;
    }

    /**
     * One core.quote.{handlerKey} check per handler with the live-price capability. A handler
     * without a self-test request is skipped without a quote call, so an account with many
     * services does not make one call each.
     *
     * @return list<DoctorCheck>
     */
    public function quoteSelfTestChecks(): array
    {
        $checks = [];

        foreach ($this->registry->all() as $key => $handler) {
            if (!$handler instanceof QuotesShippingPrices) {
                continue;
            }

            $id = 'core.quote.'.$key;

            try {
                $request = $handler->quoteSelfTestRequest();

                if ($request === null) {
                    $checks[] = new DoctorCheck($id, true, DoctorSeverity::Warning, "Live price self-test of handler '{$key}' skipped: no self-test request is available now.", installSection: 'Live prices');

                    continue;
                }

                if (!$request->selfTest) {
                    $checks[] = $this->quoteFailedCheck($id, "Handler '{$key}' returned a self-test request without selfTest set to true; no quote was made.");

                    continue;
                }

                $quote = $handler->quoteShipping($request);

                $checks[] = $quote === null
                    ? $this->quoteFailedCheck($id, "Handler '{$key}' returned no quote for its self-test request.")
                    : new DoctorCheck($id, true, DoctorSeverity::Warning, "Handler '{$key}' answered its live price self-test.", installSection: 'Live prices');
            } catch (Throwable $exception) {
                $checks[] = $this->quoteFailedCheck($id, "Live price self-test of handler '{$key}' threw ".class_basename($exception).'.');
            }
        }

        return $checks;
    }

    /**
     * Checks of the tagged providers. The tagged list is a lazy generator, so resolving a
     * provider can throw while advancing it: each advance is guarded, and a provider that
     * cannot be built yields one error check instead of crashing the doctor. A generator
     * that threw is finished, so providers after the broken one are not run.
     *
     * @return list<DoctorCheck>
     */
    private function providerChecks(): array
    {
        $iterator = match (true) {
            $this->checkProviders instanceof Iterator => $this->checkProviders,
            $this->checkProviders instanceof IteratorAggregate => $this->checkProviders->getIterator(),
            default => new ArrayIterator((array) $this->checkProviders),
        };
        /** @var Iterator<mixed, ProvidesDoctorChecks> $iterator */
        $checks = [];
        $started = false;

        while (true) {
            try {
                $started ? $iterator->next() : $iterator->rewind();
                $started = true;

                if (!$iterator->valid()) {
                    return $checks;
                }

                $provider = $iterator->current();
            } catch (Throwable $exception) {
                $checks[] = new DoctorCheck(
                    id: 'core.doctor_provider.unresolved',
                    passed: false,
                    severity: DoctorSeverity::Error,
                    message: 'A tagged doctor check provider could not be resolved ('.class_basename($exception).').',
                    fix: 'Fix the container binding of the provider tagged '.self::CHECKS_TAG.'.',
                );

                return $checks;
            }

            try {
                array_push($checks, ...$this->validatedChecks($provider->doctorChecks(), 'doctorChecks()'));
            } catch (Throwable $exception) {
                $checks[] = new DoctorCheck(
                    id: 'core.doctor_provider.'.class_basename($provider),
                    passed: false,
                    severity: DoctorSeverity::Error,
                    message: 'Doctor check provider '.class_basename($provider).' threw '.class_basename($exception).'.',
                );
            }
        }
    }

    /**
     * @return list<DoctorCheck>
     */
    private function validatedChecks(mixed $result, string $method): array
    {
        if (!is_array($result) || !array_is_list($result) || array_filter($result, static fn (mixed $item): bool => !$item instanceof DoctorCheck) !== []) {
            throw new UnexpectedValueException($method.' must return a list of DoctorCheck objects');
        }

        /** @var list<DoctorCheck> $result */
        return $result;
    }

    private function quoteFailedCheck(string $id, string $message): DoctorCheck
    {
        return new DoctorCheck(
            id: $id,
            passed: false,
            severity: DoctorSeverity::Warning,
            message: $message,
            fix: 'Check the carrier credentials and connection; until it answers, checkout falls back to the zone rates.',
            installSection: 'Live prices',
        );
    }

    private function describe(Throwable $exception): string
    {
        return class_basename($exception).': '.mb_substr($exception->getMessage(), 0, 300);
    }

    /**
     * @param  list<DoctorCheck>  $checks
     */
    public static function isOk(array $checks): bool
    {
        return array_all($checks, fn ($check) => !(!$check->passed && $check->severity === DoctorSeverity::Error));
    }

    private function columnCheck(): DoctorCheck
    {
        if (!Schema::hasColumn('shippings', 'handler')) {
            return new DoctorCheck(
                id: 'core.column',
                passed: false,
                severity: DoctorSeverity::Error,
                message: 'The shippings.handler column does not exist.',
                file: 'database/migrations',
                anchor: 'add_handler_to_shippings_table',
                fix: 'Run php artisan migrate (shipping-core loads its migration automatically).',
                installSection: 'Migrations',
            );
        }

        if (!Schema::hasIndex('shippings', ['handler'])) {
            return new DoctorCheck(
                id: 'core.column',
                passed: false,
                severity: DoctorSeverity::Warning,
                message: 'The shippings.handler column exists but is not indexed.',
                file: 'database/migrations',
                anchor: 'add_handler_to_shippings_table',
                fix: 'Run php artisan migrate: the shipping-core migration adds the missing index.',
                installSection: 'Migrations',
            );
        }

        return new DoctorCheck('core.column', true, DoctorSeverity::Error, 'The shippings.handler column exists and is indexed.');
    }

    /**
     * The shipment lifecycle tables (Phase 2b). Carrier checks stay in each handler's diagnose().
     */
    private function shipmentsTablesCheck(): DoctorCheck
    {
        $missing = array_values(array_filter(self::SHIPMENT_TABLES, static fn (string $table): bool => !Schema::hasTable($table)));

        if ($missing === []) {
            return new DoctorCheck('core.shipments_tables', true, DoctorSeverity::Error, 'The shipments and shipment_events tables exist.');
        }

        return new DoctorCheck(
            id: 'core.shipments_tables',
            passed: false,
            severity: DoctorSeverity::Error,
            message: 'Missing tables: '.implode(', ', $missing).'.',
            file: 'database/migrations',
            anchor: 'create_shipments_table',
            fix: 'Run php artisan migrate (shipping-core loads its migrations automatically).',
            installSection: 'Migrations',
        );
    }

    /**
     * order_items.shipment_line_key: the shipment line each order item travels on. Without it
     * ShipmentService cannot split an order's cash on delivery per parcel and keeps the old rule
     * (the first collecting parcel collects the whole total), so this is a warning only.
     */
    private function orderItemsLineKeyCheck(): DoctorCheck
    {
        if (Schema::hasTable('order_items') && Schema::hasColumn('order_items', 'shipment_line_key')) {
            return new DoctorCheck('core.order_items_line_key', true, DoctorSeverity::Warning, 'The order_items.shipment_line_key column exists.');
        }

        return new DoctorCheck(
            id: 'core.order_items_line_key',
            passed: false,
            severity: DoctorSeverity::Warning,
            message: 'The order_items.shipment_line_key column does not exist. Cash on delivery for multi-parcel orders falls back to the first parcel.',
            file: 'database/migrations',
            anchor: 'add_shipment_line_key_to_order_items_table',
            fix: 'Run php artisan migrate (shipping-core loads its migration automatically), then make the host OrderCreator write the key (INSTALL.md, Host adoption, Pair 12).',
            installSection: 'Migrations',
        );
    }

    private function handlersRegisteredCheck(): DoctorCheck
    {
        $fix = 'Install and register the carrier package that provides the handler, or clear shippings.handler on those rows.';

        if (!Schema::hasColumn('shippings', 'handler')) {
            return new DoctorCheck(
                id: 'core.handlers_registered',
                passed: false,
                severity: DoctorSeverity::Error,
                message: 'Cannot check handlers: the shippings.handler column is missing.',
                fix: 'Fix core.column first.',
                installSection: 'Migrations',
            );
        }

        /** @var array<string, list<int>> $unknown */
        $unknown = [];

        foreach (DB::table('shippings')->whereNotNull('handler')->orderBy('id')->get(['id', 'handler']) as $row) {
            $handler = (string) $row->handler;

            if (!$this->registry->has($handler)) {
                $unknown[$handler][] = (int) $row->id;
            }
        }

        if ($unknown === []) {
            return new DoctorCheck('core.handlers_registered', true, DoctorSeverity::Error, 'Every shippings.handler value is registered.');
        }

        $parts = [];

        foreach ($unknown as $key => $ids) {
            $parts[] = "'{$key}' (shippings ids ".implode(', ', $ids).')';
        }

        return new DoctorCheck(
            id: 'core.handlers_registered',
            passed: false,
            severity: DoctorSeverity::Error,
            message: 'Unregistered handler keys: '.implode('; ', $parts).'.',
            fix: $fix,
            installSection: 'Composer',
        );
    }

    private function legacyConstantCheck(): DoctorCheck
    {
        $found = $this->findLegacyConstant($this->legacyScanPath ?? base_path('app'));

        if ($found === []) {
            return new DoctorCheck('core.legacy_constant', true, DoctorSeverity::Error, self::LEGACY_CONSTANT.' is no longer used.');
        }

        $matches = array_map(static fn (array $hit): string => $hit['file'].':'.$hit['line'], $found);
        $shown = array_slice($matches, 0, self::MAX_LISTED);
        $more = count($matches) - count($shown);

        return new DoctorCheck(
            id: 'core.legacy_constant',
            passed: false,
            severity: DoctorSeverity::Error,
            message: self::LEGACY_CONSTANT.' is still used in: '.implode(', ', $shown).($more > 0 ? " and {$more} more" : '').'.',
            file: $found[0]['file'],
            anchor: self::LEGACY_CONSTANT,
            fix: 'Replace the id check with the handler registry: ShippingHandlerRegistry::get($shipping->handler)?->requiresDeliveryPoint().',
            installSection: self::INSTALL_ADOPTION,
        );
    }

    /**
     * Finds identifier tokens naming the legacy constant, so comments and strings never match.
     *
     * @return list<array{file: string, line: int}> files relative to base_path()
     */
    private function findLegacyConstant(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }

        $hits = [];
        $root = rtrim(base_path(), '/').'/';
        $identifiers = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE];
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
            RecursiveIteratorIterator::CATCH_GET_CHILD,
        );

        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            $path = $file->getPathname();

            if (!$file->isFile() || $file->getExtension() !== 'php' || !is_readable($path)) {
                continue;
            }

            $code = @file_get_contents($path);

            if ($code === false) {
                continue;
            }

            $relative = str_starts_with($path, $root) ? substr($path, strlen($root)) : $path;

            try {
                $tokens = token_get_all($code);
            } catch (Throwable) {
                continue;
            }

            foreach ($tokens as $token) {
                if (!is_array($token) || !in_array($token[0], $identifiers, true)) {
                    continue;
                }

                if ($token[1] === self::LEGACY_CONSTANT || str_ends_with($token[1], '\\'.self::LEGACY_CONSTANT)) {
                    $hits[] = ['file' => $relative, 'line' => $token[2]];
                }
            }
        }

        usort($hits, static fn (array $x, array $y): int => [$x['file'], $x['line']] <=> [$y['file'], $y['line']]);

        return $hits;
    }

    private function adoptionMarkerCheck(): DoctorCheck
    {
        $adopted = config('coreshop-shipping.adopted', 0);
        $version = is_numeric($adopted) ? (int) $adopted : 0;

        if ($version >= ShippingHandlerRegistry::CONTRACT_VERSION) {
            return new DoctorCheck('host.adoption.marker', true, DoctorSeverity::Error, "Host adoption marker is {$version}.");
        }

        return new DoctorCheck(
            id: 'host.adoption.marker',
            passed: false,
            severity: DoctorSeverity::Error,
            message: "Host has not adopted shipping-core (adopted = {$version}, required ".ShippingHandlerRegistry::CONTRACT_VERSION.').',
            file: 'config/coreshop-shipping.php',
            anchor: 'adopted',
            fix: "Finish the host adoption edits, then set 'adopted' => ".ShippingHandlerRegistry::CONTRACT_VERSION.' in config/coreshop-shipping.php.',
            installSection: self::INSTALL_ADOPTION,
        );
    }

    /**
     * @return list<DoctorCheck>
     */
    private function paymentRuleChecks(): array
    {
        $file = 'config/coreshop-shipping.php';
        $rules = config('coreshop-shipping.payment_rules');
        $problems = [];
        $unregistered = [];

        if (!is_array($rules)) {
            $problems[] = 'payment_rules is missing or not an array';
        } else {
            $ids = $rules['on_delivery_payment_ids'] ?? null;
            $byHandler = $rules['on_delivery_by_handler'] ?? null;
            $idsValid = is_array($ids) && array_is_list($ids)
                && array_filter($ids, static fn (mixed $id): bool => !is_int($id) || $id < 1) === [];

            if (!is_array($ids)) {
                $problems[] = 'on_delivery_payment_ids is missing or not an array';
            } elseif (!$idsValid) {
                $problems[] = 'on_delivery_payment_ids must be a list of positive integers';
            }

            if (!is_array($byHandler)) {
                $problems[] = 'on_delivery_by_handler is missing or not an array';
            } else {
                foreach ($byHandler as $key => $value) {
                    $key = (string) $key;
                    $isWildcard = preg_match(OnDeliveryPaymentMap::WILDCARD_PATTERN, $key) === 1;
                    $isDoorPoint = is_array($value);

                    if (str_contains($key, '*') && !$isWildcard) {
                        $problems[] = "on_delivery_by_handler['{$key}'] is not a valid wildcard (use a prefix ending in _*)";
                    }

                    if ($isDoorPoint && (array_keys($value) !== ['door', 'point'] && array_keys($value) !== ['point', 'door'])) {
                        $problems[] = "on_delivery_by_handler['{$key}'] must have exactly the keys door and point";
                        $value = [];
                    }

                    foreach ($isDoorPoint ? $value : [$value] as $paymentId) {
                        if ($idsValid && !in_array($paymentId, $ids, true)) {
                            $problems[] = "on_delivery_by_handler['{$key}'] is not listed in on_delivery_payment_ids";
                        }
                    }

                    if ($key === ShippingHandlerRegistry::NO_HANDLER_KEY) {
                        continue;
                    }

                    $matches = $isWildcard
                        ? array_any(array_keys($this->registry->all()), static fn (string $handlerKey): bool => str_starts_with($handlerKey, substr($key, 0, -1)))
                        : $this->registry->has($key);

                    if (!$matches) {
                        $unregistered[] = $key;
                    }
                }
            }
        }

        $shape = $problems === []
            ? new DoctorCheck('core.payment_rules', true, DoctorSeverity::Error, 'payment_rules is well formed.')
            : new DoctorCheck(
                id: 'core.payment_rules',
                passed: false,
                severity: DoctorSeverity::Error,
                message: 'payment_rules is invalid: '.implode('; ', $problems).'.',
                file: $file,
                anchor: 'payment_rules',
                fix: 'Restate both keys (on_delivery_payment_ids, on_delivery_by_handler): a host file replaces the whole array.',
                installSection: self::INSTALL_ADOPTION,
            );

        $handlers = $unregistered === []
            ? new DoctorCheck('core.payment_rules.handlers', true, DoctorSeverity::Warning, 'Every on_delivery_by_handler key is a registered handler.')
            : new DoctorCheck(
                id: 'core.payment_rules.handlers',
                passed: false,
                severity: DoctorSeverity::Warning,
                message: 'on_delivery_by_handler has unregistered handler keys: '.implode(', ', $unregistered).'.',
                file: $file,
                anchor: 'on_delivery_by_handler',
                fix: 'Remove the key or install the carrier package that registers it.',
                installSection: self::INSTALL_ADOPTION,
            );

        return [$shape, $handlers];
    }
}
