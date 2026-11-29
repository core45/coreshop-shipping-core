<?php

declare(strict_types=1);

use Core45\Shipping\Contracts\ProvidesDoctorChecks;
use Core45\Shipping\Doctor\DoctorCheck;
use Core45\Shipping\Doctor\DoctorSeverity;
use Core45\Shipping\Doctor\ShippingDoctor;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('resolves the doctor from the container with the tagged check providers', function (): void {
    $this->app->bind('test.doctor-provider', fn (): ProvidesDoctorChecks => new class implements ProvidesDoctorChecks
    {
        public function doctorChecks(): array
        {
            return [new DoctorCheck('tagged.provider', true, DoctorSeverity::Error, 'ok')];
        }
    });
    $this->app->tag(['test.doctor-provider'], ShippingDoctor::CHECKS_TAG);

    $ids = array_map(static fn (DoctorCheck $check): string => $check->id, app(ShippingDoctor::class)->run());

    expect($ids)->toContain('tagged.provider');
});

it('resolves the doctor with no tagged providers', function (): void {
    expect(app(ShippingDoctor::class)->run())->not->toBeEmpty();
});

it('reports a tagged provider that fails to resolve instead of crashing the doctor', function (): void {
    $this->app->bind('test.broken-provider', fn (): ProvidesDoctorChecks => throw new RuntimeException('no binding'));
    $this->app->tag(['test.broken-provider'], ShippingDoctor::CHECKS_TAG);

    $checks = app(ShippingDoctor::class)->run();
    $error = array_values(array_filter($checks, static fn (DoctorCheck $check): bool => $check->id === 'core.doctor_provider.unresolved'));

    expect($error)->toHaveCount(1)
        ->and($error[0]->passed)->toBeFalse()
        ->and($error[0]->severity)->toBe(DoctorSeverity::Error)
        ->and($error[0]->message)->toContain('RuntimeException')->and($error[0]->message)->not->toContain('no binding')
        ->and(array_map(static fn (DoctorCheck $check): string => $check->id, $checks))->toContain('core.column');
});
