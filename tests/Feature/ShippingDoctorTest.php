<?php

declare(strict_types=1);

use App\Models\Currency;
use App\Models\Shipping;
use Carbon\CarbonImmutable;
use Core45\Shipping\Contracts\ProvidesDoctorChecks;
use Core45\Shipping\Contracts\ShippingHandler;
use Core45\Shipping\DeliveryPoint;
use Core45\Shipping\Doctor\DoctorCheck;
use Core45\Shipping\Doctor\DoctorSeverity;
use Core45\Shipping\Doctor\ShippingDoctor;
use Core45\Shipping\Pricing\Parcel;
use Core45\Shipping\Pricing\ShippingPriceQuote;
use Core45\Shipping\Pricing\ShippingPriceRequest;
use Core45\Shipping\ShippingHandlerRegistry;
use Core45\Shipping\Tests\Support\FakeQuotingHandler;
use Core45\Shipping\Tests\Support\FakeShippingHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->scanDir = sys_get_temp_dir().'/doctor-'.uniqid();
    mkdir($this->scanDir);
    $this->app->singleton(ShippingHandlerRegistry::class);
    $this->app->bind(ShippingDoctor::class, fn () => new ShippingDoctor(app(ShippingHandlerRegistry::class), $this->scanDir));
    config([
        'coreshop-shipping.adopted' => 1,
        'coreshop-shipping.payment_rules' => [
            'on_delivery_payment_ids' => [2, 10],
            'on_delivery_by_handler' => ['_no_handler' => 2],
        ],
    ]);
});

afterEach(function (): void {
    removeDirectory($this->scanDir);
});

function removeDirectory(string $directory): void
{
    foreach (glob($directory.'/{,.}*', GLOB_BRACE) ?: [] as $entry) {
        if (in_array(basename($entry), ['.', '..'], true)) {
            continue;
        }

        is_dir($entry) && !is_link($entry) ? removeDirectory($entry) : unlink($entry);
    }

    rmdir($directory);
}

function doctorCheck(string $id): DoctorCheck
{
    foreach (app(ShippingDoctor::class)->run() as $check) {
        if ($check->id === $id) {
            return $check;
        }
    }

    throw new RuntimeException("No check {$id}");
}

it('passes the column check when the indexed column exists', function (): void {
    expect(doctorCheck('core.column')->passed)->toBeTrue();
});

it('fails the column check as an error when the column is missing', function (): void {
    Schema::table('shippings', function ($table): void {
        $table->dropIndex(['handler']);
        $table->dropColumn('handler');
    });

    $check = doctorCheck('core.column');

    expect($check->passed)->toBeFalse()->and($check->severity)->toBe(DoctorSeverity::Error);
    expect(doctorCheck('core.handlers_registered')->passed)->toBeFalse();
});

it('warns when the column is not indexed', function (): void {
    Schema::table('shippings', fn ($table) => $table->dropIndex(['handler']));

    $check = doctorCheck('core.column');

    expect($check->passed)->toBeFalse()->and($check->severity)->toBe(DoctorSeverity::Warning);
});

it('passes when every handler value is registered', function (): void {
    app(ShippingHandlerRegistry::class)->extend(new FakeShippingHandler('fake_locker'));
    Shipping::factory()->create(['handler' => 'fake_locker']);
    Shipping::factory()->create(['handler' => null]);

    expect(doctorCheck('core.handlers_registered')->passed)->toBeTrue();
});

it('names unknown handler keys and their row ids', function (): void {
    $row = Shipping::factory()->create(['handler' => 'ghost_carrier']);

    $check = doctorCheck('core.handlers_registered');

    expect($check->passed)->toBeFalse()
        ->and($check->message)->toContain('ghost_carrier')->toContain((string) $row->id);
});

it('passes the legacy constant check on a clean directory', function (): void {
    file_put_contents($this->scanDir.'/Clean.php', "<?php\necho 1;\n");

    expect(doctorCheck('core.legacy_constant')->passed)->toBeTrue();
});

it('lists file and line of the legacy constant', function (): void {
    file_put_contents($this->scanDir.'/Legacy.php', "<?php\n\nreturn Foo::DELIVERY_POINT_SHIPPING_ID;\n");

    $check = doctorCheck('core.legacy_constant');

    expect($check->passed)->toBeFalse()
        ->and($check->message)->toContain('Legacy.php:3')
        ->and($check->anchor)->toBe('DELIVERY_POINT_SHIPPING_ID');
});

it('ignores the legacy constant in comments and strings', function (): void {
    file_put_contents($this->scanDir.'/Mentions.php', "<?php\n// DELIVERY_POINT_SHIPPING_ID\n/* DELIVERY_POINT_SHIPPING_ID */\n\$a = 'DELIVERY_POINT_SHIPPING_ID';\n\$b = \"DELIVERY_POINT_SHIPPING_ID\";\n");

    expect(doctorCheck('core.legacy_constant')->passed)->toBeTrue();
});

it('finds a qualified legacy constant in a nested directory with a project-relative file', function (): void {
    mkdir($this->scanDir.'/Deep/Er', 0777, true);
    file_put_contents($this->scanDir.'/Deep/Er/Use.php', "<?php\n\n\$x = \\App\\DTOs\\ShippingQuoteLine::DELIVERY_POINT_SHIPPING_ID;\n");

    $check = doctorCheck('core.legacy_constant');

    expect($check->passed)->toBeFalse()
        ->and($check->file)->not->toContain(':')->toEndWith('Deep/Er/Use.php')
        ->and($check->message)->toContain('Deep/Er/Use.php:3');
});

it('skips an unreadable file without warnings', function (): void {
    $path = $this->scanDir.'/Locked.php';
    file_put_contents($path, "<?php\nreturn Foo::DELIVERY_POINT_SHIPPING_ID;\n");
    chmod($path, 0000);

    $check = doctorCheck('core.legacy_constant');
    chmod($path, 0644);

    expect($check)->toBeInstanceOf(DoctorCheck::class);
});

it('reports a database failure as core.database instead of throwing', function (): void {
    $original = config('database.default');
    config(['database.default' => 'missing_connection']);

    try {
        $check = doctorCheck('core.database');
    } finally {
        config(['database.default' => $original]);
    }

    expect($check->passed)->toBeFalse()->and($check->severity)->toBe(DoctorSeverity::Error)->and($check->fix)->not->toBeNull()
        ->and($check->message)->toMatch('/\(\w+, code [^)]*\)\.$/');
});

it('reports a handler returning invalid diagnose output', function (): void {
    $registry = app(ShippingHandlerRegistry::class);
    $registry->extend(new FakeShippingHandler('junk', diagnoseChecks: ['nope']));
    $registry->extend(new FakeShippingHandler('keyed', diagnoseChecks: ['a' => new DoctorCheck('keyed.a', true, DoctorSeverity::Error, 'ok')]));

    foreach (['junk', 'keyed'] as $key) {
        $check = doctorCheck("handler.{$key}.diagnose");
        expect($check->passed)->toBeFalse()->and($check->severity)->toBe(DoctorSeverity::Error);
    }
});

it('warns about duplicate check ids across handlers', function (): void {
    $registry = app(ShippingHandlerRegistry::class);
    $registry->extend(new FakeShippingHandler('one', diagnoseChecks: [new DoctorCheck('dup.x', true, DoctorSeverity::Error, 'ok')]));
    $registry->extend(new FakeShippingHandler('two', diagnoseChecks: [new DoctorCheck('dup.x', true, DoctorSeverity::Error, 'ok')]));

    $check = doctorCheck('core.duplicate_ids');

    expect($check->passed)->toBeFalse()->and($check->severity)->toBe(DoctorSeverity::Warning)->and($check->message)->toContain('dup.x');
});

it('limits a diagnose exception message and prefixes the class name', function (): void {
    app(ShippingHandlerRegistry::class)->extend(new class implements ShippingHandler
    {
        public function key(): string
        {
            return 'long';
        }

        public function label(): string
        {
            return 'Long';
        }

        public function requiresDeliveryPoint(): bool
        {
            return false;
        }

        public function pickerComponent(): ?string
        {
            return null;
        }

        public function resolvePoint(string $code): ?DeliveryPoint
        {
            return null;
        }

        public function supportsCashOnDelivery(): bool
        {
            return false;
        }

        public function maxCashOnDeliveryAmount(Currency $currency): ?int
        {
            return null;
        }

        public function diagnose(): array
        {
            throw new RuntimeException(str_repeat('x', 1000));
        }
    });

    $message = doctorCheck('handler.long.diagnose')->message;

    expect($message)->toContain('RuntimeException')->and($message)->not->toContain('xxx')->and(strlen($message))->toBeLessThan(400);
});

it('keeps JSON valid when a message holds invalid UTF-8', function (): void {
    app(ShippingHandlerRegistry::class)->extend(new FakeShippingHandler('bad', diagnoseChecks: [new DoctorCheck('bad.a', true, DoctorSeverity::Error, "broken \xB1\x31 bytes")]));

    Artisan::call('shipping:doctor', ['--json' => true]);
    $data = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($data['checks'])->not->toBeEmpty();
});

it('prints markup-like text verbatim and a split summary', function (): void {
    app(ShippingHandlerRegistry::class)->extend(new FakeShippingHandler('tagged', diagnoseChecks: [new DoctorCheck('tagged.a', true, DoctorSeverity::Error, 'see <info>x</info> here')]));
    config(['coreshop-shipping.adopted' => 0]);

    Artisan::call('shipping:doctor');
    $output = Artisan::output();

    expect($output)->toContain('see <info>x</info> here')
        ->and($output)->toMatch('/\d+ checks: \d+ passed, \d+ warnings?, 1 error\. FAILED/');
});

it('fails the adoption marker below the contract version', function (): void {
    config(['coreshop-shipping.adopted' => 0]);

    $check = doctorCheck('host.adoption.marker');

    expect($check->passed)->toBeFalse()
        ->and($check->file)->toBe('config/coreshop-shipping.php')
        ->and($check->installSection)->toBe('Host adoption');
    config(['coreshop-shipping.adopted' => 1]);
    expect(doctorCheck('host.adoption.marker')->passed)->toBeTrue();
});

it('passes well formed payment rules', function (): void {
    expect(doctorCheck('core.payment_rules')->passed)->toBeTrue()
        ->and(doctorCheck('core.payment_rules.handlers')->passed)->toBeTrue();
});

it('fails malformed payment rules', function (array $rules): void {
    config(['coreshop-shipping.payment_rules' => $rules]);

    expect(doctorCheck('core.payment_rules')->passed)->toBeFalse();
})->with([
    'missing key' => [['on_delivery_payment_ids' => [2]]],
    'not a list' => [['on_delivery_payment_ids' => ['a' => 2], 'on_delivery_by_handler' => []]],
    'zero id' => [['on_delivery_payment_ids' => [0], 'on_delivery_by_handler' => []]],
    'string id' => [['on_delivery_payment_ids' => ['2'], 'on_delivery_by_handler' => []]],
    'value not in ids' => [['on_delivery_payment_ids' => [2], 'on_delivery_by_handler' => ['_no_handler' => 5]]],
]);

it('warns, not fails, for an unregistered payment rules handler key', function (): void {
    config(['coreshop-shipping.payment_rules.on_delivery_by_handler' => ['_no_handler' => 2, 'ghost' => 10]]);

    $check = doctorCheck('core.payment_rules.handlers');

    expect($check->passed)->toBeFalse()->and($check->severity)->toBe(DoctorSeverity::Warning)
        ->and($check->message)->toContain('ghost');
    expect(doctorCheck('core.payment_rules')->passed)->toBeTrue();
});

it('accepts a well-formed wildcard mapping', function (): void {
    app(ShippingHandlerRegistry::class)->extend(new FakeShippingHandler('apaczka_1'));
    config(['coreshop-shipping.payment_rules.on_delivery_by_handler' => ['_no_handler' => 2, 'apaczka_*' => ['door' => 2, 'point' => 10]]]);

    expect(doctorCheck('core.payment_rules')->passed)->toBeTrue()
        ->and(doctorCheck('core.payment_rules.handlers')->passed)->toBeTrue();
});

it('fails core.payment_rules for a door/point value missing a key or naming an id outside on_delivery_payment_ids', function (array $value): void {
    config(['coreshop-shipping.payment_rules.on_delivery_by_handler' => ['apaczka_*' => $value]]);

    expect(doctorCheck('core.payment_rules')->passed)->toBeFalse();
})->with([
    'missing point' => [['door' => 2]],
    'id outside the list' => [['door' => 2, 'point' => 99]],
]);

it('warns core.payment_rules.handlers when a wildcard matches no registered handler', function (): void {
    config(['coreshop-shipping.payment_rules.on_delivery_by_handler' => ['apaczka_*' => 2]]);

    $check = doctorCheck('core.payment_rules.handlers');

    expect($check->passed)->toBeFalse()->and($check->severity)->toBe(DoctorSeverity::Warning)
        ->and($check->message)->toContain('apaczka_*');
});

it('appends handler checks in registration order and survives a throwing diagnose', function (): void {
    $registry = app(ShippingHandlerRegistry::class);
    $registry->extend(new FakeShippingHandler('first', diagnoseChecks: [new DoctorCheck('first.a', true, DoctorSeverity::Error, 'ok')]));
    $registry->extend(new class implements ShippingHandler
    {
        public function key(): string
        {
            return 'boom';
        }

        public function label(): string
        {
            return 'Boom';
        }

        public function requiresDeliveryPoint(): bool
        {
            return false;
        }

        public function pickerComponent(): ?string
        {
            return null;
        }

        public function resolvePoint(string $code): ?DeliveryPoint
        {
            return null;
        }

        public function supportsCashOnDelivery(): bool
        {
            return false;
        }

        public function maxCashOnDeliveryAmount(Currency $currency): ?int
        {
            return null;
        }

        public function diagnose(): array
        {
            throw new RuntimeException('kaput');
        }
    });
    $registry->extend(new FakeShippingHandler('last', diagnoseChecks: [new DoctorCheck('last.a', true, DoctorSeverity::Error, 'ok')]));

    $ids = array_map(fn (DoctorCheck $c): string => $c->id, app(ShippingDoctor::class)->run());

    expect(array_slice($ids, -3))->toBe(['first.a', 'handler.boom.diagnose', 'last.a']);
    $boom = doctorCheck('handler.boom.diagnose');
    expect($boom->passed)->toBeFalse()->and($boom->severity)->toBe(DoctorSeverity::Error)->and($boom->message)->toContain('RuntimeException')->and($boom->message)->not->toContain('kaput');
});

it('prints one JSON object and exits 0 when no error check fails', function (): void {
    config(['coreshop-shipping.payment_rules.on_delivery_by_handler' => ['_no_handler' => 2, 'ghost' => 10]]);

    $this->artisan('shipping:doctor', ['--json' => true])->assertExitCode(0);
    Illuminate\Support\Facades\Artisan::call('shipping:doctor', ['--json' => true]);
    $data = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($data['ok'])->toBeTrue()
        ->and(array_keys($data))->toBe(['ok', 'checks'])
        ->and(array_keys($data['checks'][0]))->toBe(['id', 'passed', 'severity', 'message', 'file', 'anchor', 'fix', 'install_section']);
});

it('exits 1 with an error failure and prints human lines', function (): void {
    config(['coreshop-shipping.adopted' => 0]);

    $this->artisan('shipping:doctor')
        ->expectsOutputToContain('[FAIL] host.adoption.marker')
        ->expectsOutputToContain('anchor: adopted')
        ->expectsOutputToContain('FAILED')
        ->assertExitCode(1);

    $this->artisan('shipping:doctor', ['--json' => true])->assertExitCode(1);
});

it('passes the order items line key check when the column exists', function (): void {
    expect(doctorCheck('core.order_items_line_key')->passed)->toBeTrue();
});

it('only warns when order items cannot record their shipment line, pointing at an existing INSTALL.md section', function (): void {
    Schema::table('order_items', function ($table): void {
        $table->dropColumn('shipment_line_key');
    });

    $check = doctorCheck('core.order_items_line_key');
    $headings = array_map(
        static fn (string $line): string => trim(substr($line, 3)),
        array_filter(file(__DIR__.'/../../INSTALL.md', FILE_IGNORE_NEW_LINES) ?: [], static fn (string $line): bool => str_starts_with($line, '## ')),
    );

    expect($check->passed)->toBeFalse()
        ->and($check->severity)->toBe(DoctorSeverity::Warning)
        ->and($check->message)->toContain('Cash on delivery for multi-parcel orders falls back to the first parcel')
        ->and($headings)->toContain($check->installSection)
        ->and(ShippingDoctor::isOk(app(ShippingDoctor::class)->run()))->toBeTrue();
});

function quotingHandler(string $key = 'fake_quoting'): FakeQuotingHandler
{
    $handler = new FakeQuotingHandler($key);
    $handler->selfTestRequest = new ShippingPriceRequest(1, 'PL', '00-001', 'Warszawa', null, [new Parcel(1000, null, null, null)], 10000, 'PLN', selfTest: true);
    app(ShippingHandlerRegistry::class)->extend($handler);

    return $handler;
}

it('passes core.quote for a quoting handler that answers its self-test', function (): void {
    $handler = quotingHandler();
    $handler->quote = new ShippingPriceQuote(1299, 'PLN', CarbonImmutable::now());

    $check = doctorCheck('core.quote.fake_quoting');

    expect($check->passed)->toBeTrue()
        ->and($check->severity)->toBe(DoctorSeverity::Warning)
        ->and($check->installSection)->toBe('Live prices')
        ->and($handler->quoted)->toHaveCount(1)
        ->and($handler->quoted[0]->selfTest)->toBeTrue();
});

it('warns when the self-test quote is null or throws', function (?Throwable $failure): void {
    $handler = quotingHandler();
    $handler->failWith = $failure;

    $check = doctorCheck('core.quote.fake_quoting');

    expect($check->passed)->toBeFalse()
        ->and($check->severity)->toBe(DoctorSeverity::Warning)
        ->and($check->installSection)->toBe('Live prices');

    if ($failure instanceof Throwable) {
        expect($check->message)->toContain('RuntimeException')
            ->and($check->message)->not->toContain('secret-detail')
            ->and($check->message)->not->toContain('#0');
    }
})->with([
    'null quote' => [null],
    'throws' => [new RuntimeException('secret-detail')],
]);

it('runs no quote check for a handler without the capability', function (): void {
    app(ShippingHandlerRegistry::class)->extend(new FakeShippingHandler('plain'));

    $ids = array_map(static fn (DoctorCheck $check): string => $check->id, app(ShippingDoctor::class)->run());

    expect(array_filter($ids, static fn (string $id): bool => str_starts_with($id, 'core.quote.')))->toBe([]);
});

it('passes core.quote as skipped without a quote call when the self-test request is null', function (): void {
    $handler = new FakeQuotingHandler('fake_quoting');
    app(ShippingHandlerRegistry::class)->extend($handler);

    $check = doctorCheck('core.quote.fake_quoting');

    expect($check->passed)->toBeTrue()
        ->and($check->installSection)->toBe('Live prices')
        ->and($check->message)->toContain('skipped')
        ->and($handler->quoted)->toBe([]);
});

it('warns without a quote call when the self-test request is not flagged selfTest', function (): void {
    $handler = quotingHandler();
    $handler->selfTestRequest = new ShippingPriceRequest(1, 'PL', null, null, null, [new Parcel(null, null, null, null)], 1000, 'PLN');

    $check = doctorCheck('core.quote.fake_quoting');

    expect($check->passed)->toBeFalse()
        ->and($check->severity)->toBe(DoctorSeverity::Warning)
        ->and($check->message)->toContain('selfTest')
        ->and($handler->quoted)->toBe([]);
});

function checkProvider(callable $checks): ProvidesDoctorChecks
{
    return new readonly class($checks) implements ProvidesDoctorChecks
    {
        public function __construct(private Closure $checks) {}

        public function doctorChecks(): array
        {
            return ($this->checks)();
        }
    };
}

it('runs tagged check providers with no handler registered', function (): void {
    $provider = checkProvider(fn (): array => [new DoctorCheck('provider.a', true, DoctorSeverity::Error, 'ok')]);
    $doctor = new ShippingDoctor(app(ShippingHandlerRegistry::class), $this->scanDir, [$provider]);

    $ids = array_map(static fn (DoctorCheck $check): string => $check->id, $doctor->run());

    expect(app(ShippingHandlerRegistry::class)->all())->toBe([])
        ->and($ids)->toContain('provider.a', 'core.column')
        ->and(array_search('provider.a', $ids, true))->toBeGreaterThan(array_search('core.column', $ids, true));
});

it('places provider checks after the core checks and before handler checks', function (): void {
    app(ShippingHandlerRegistry::class)->extend(new FakeShippingHandler('first', diagnoseChecks: [new DoctorCheck('first.a', true, DoctorSeverity::Error, 'ok')]));
    $provider = checkProvider(fn (): array => [new DoctorCheck('provider.a', true, DoctorSeverity::Error, 'ok')]);

    $ids = array_map(static fn (DoctorCheck $check): string => $check->id, new ShippingDoctor(app(ShippingHandlerRegistry::class), $this->scanDir, [$provider])->run());

    expect(array_slice($ids, -2))->toBe(['provider.a', 'first.a']);
});

it('reports a throwing provider as an error', function (): void {
    $provider = checkProvider(fn (): array => throw new RuntimeException('kaput'));

    $checks = new ShippingDoctor(app(ShippingHandlerRegistry::class), $this->scanDir, [$provider])->run();
    $error = array_values(array_filter($checks, static fn (DoctorCheck $check): bool => str_starts_with($check->id, 'core.doctor_provider.')));

    expect($error)->toHaveCount(1)
        ->and($error[0]->passed)->toBeFalse()
        ->and($error[0]->severity)->toBe(DoctorSeverity::Error)
        ->and($error[0]->message)->toContain('RuntimeException')->and($error[0]->message)->not->toContain('kaput');
});

it('reports a provider returning a non-DoctorCheck as an error', function (): void {
    $provider = checkProvider(fn (): array => ['not a check']);

    $checks = new ShippingDoctor(app(ShippingHandlerRegistry::class), $this->scanDir, [$provider])->run();
    $error = array_values(array_filter($checks, static fn (DoctorCheck $check): bool => str_starts_with($check->id, 'core.doctor_provider.')));

    expect($error)->toHaveCount(1)
        ->and($error[0]->passed)->toBeFalse()
        ->and($error[0]->severity)->toBe(DoctorSeverity::Error);
});

it('keeps secrets from exception messages out of provider checks', function (): void {
    $secret = 'sk-synthetic-secret-123';
    $provider = checkProvider(fn (): array => throw new RuntimeException($secret));

    $checks = new ShippingDoctor(app(ShippingHandlerRegistry::class), $this->scanDir, [$provider])->run();
    $json = json_encode(array_map(static fn (DoctorCheck $check): string => $check->message, $checks), JSON_THROW_ON_ERROR);

    expect($json)->not->toContain($secret)->and($json)->toContain('RuntimeException');
});
