<?php

declare(strict_types=1);

namespace Core45\Shipping\Doctor;

use Core45\Shipping\ShippingHandlerRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;

/**
 * Builds the checks shown by shipping:doctor: the core checks first, then each registered
 * handler's diagnose() in registration order.
 */
final readonly class ShippingDoctor
{
    private const string LEGACY_CONSTANT = 'DELIVERY_POINT_SHIPPING_ID';

    private const string INSTALL_ADOPTION = 'Host adoption';

    private const int MAX_LISTED = 20;

    /**
     * @param  string|null  $legacyScanPath  Directory scanned for the legacy constant; defaults to base_path('app').
     */
    public function __construct(
        private ShippingHandlerRegistry $registry,
        private ?string $legacyScanPath = null,
    ) {}

    /**
     * @return list<DoctorCheck>
     */
    public function run(): array
    {
        $checks = [
            $this->columnCheck(),
            $this->handlersRegisteredCheck(),
            $this->legacyConstantCheck(),
            $this->adoptionMarkerCheck(),
            ...$this->paymentRuleChecks(),
        ];

        foreach ($this->registry->all() as $key => $handler) {
            try {
                foreach ($handler->diagnose() as $check) {
                    $checks[] = $check;
                }
            } catch (Throwable $exception) {
                $checks[] = new DoctorCheck(
                    id: 'handler.'.$key.'.diagnose',
                    passed: false,
                    severity: DoctorSeverity::Error,
                    message: "diagnose() of handler '{$key}' threw: ".$exception->getMessage(),
                );
            }
        }

        return $checks;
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
        $matches = $this->findLegacyConstant($this->legacyScanPath ?? base_path('app'));

        if ($matches === []) {
            return new DoctorCheck('core.legacy_constant', true, DoctorSeverity::Error, self::LEGACY_CONSTANT.' is no longer used.');
        }

        $shown = array_slice($matches, 0, self::MAX_LISTED);
        $more = count($matches) - count($shown);

        return new DoctorCheck(
            id: 'core.legacy_constant',
            passed: false,
            severity: DoctorSeverity::Error,
            message: self::LEGACY_CONSTANT.' is still used in: '.implode(', ', $shown).($more > 0 ? " and {$more} more" : '').'.',
            file: $matches[0],
            anchor: self::LEGACY_CONSTANT,
            fix: 'Replace the id check with the handler registry: ShippingHandlerRegistry::get($shipping->handler)?->requiresDeliveryPoint().',
            installSection: self::INSTALL_ADOPTION,
        );
    }

    /**
     * @return list<string> file:line entries relative to base_path()
     */
    private function findLegacyConstant(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }

        $matches = [];
        $root = rtrim(base_path(), '/').'/';
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS));

        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $lines = file($file->getPathname(), FILE_IGNORE_NEW_LINES);

            foreach ($lines === false ? [] : $lines as $index => $line) {
                if (str_contains($line, self::LEGACY_CONSTANT)) {
                    $path = $file->getPathname();
                    $matches[] = (str_starts_with($path, $root) ? substr($path, strlen($root)) : $path).':'.($index + 1);
                }
            }
        }

        sort($matches);

        return $matches;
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
                foreach ($byHandler as $key => $paymentId) {
                    $key = (string) $key;

                    if ($idsValid && !in_array($paymentId, $ids, true)) {
                        $problems[] = "on_delivery_by_handler['{$key}'] is not listed in on_delivery_payment_ids";
                    }

                    if ($key !== ShippingHandlerRegistry::NO_HANDLER_KEY && !$this->registry->has($key)) {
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
