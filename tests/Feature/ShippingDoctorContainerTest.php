<?php

declare(strict_types=1);

use Core45\Shipping\Contracts\ProvidesDoctorChecks;
use Core45\Shipping\Doctor\DoctorCheck;
use Core45\Shipping\Doctor\DoctorCheckProviders;
use Core45\Shipping\Doctor\DoctorSeverity;
use Core45\Shipping\Doctor\ShippingDoctor;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

final class HealthyDoctorProvider implements ProvidesDoctorChecks
{
    public function doctorChecks(): array
    {
        return [new DoctorCheck('healthy.provider', true, DoctorSeverity::Error, 'ok')];
    }
}

final class BrokenDoctorProvider implements ProvidesDoctorChecks
{
    public function __construct()
    {
        throw new RuntimeException('sk-synthetic-secret-123');
    }

    public function doctorChecks(): array
    {
        return [];
    }
}

function containerDoctorIds(): array
{
    return array_map(static fn (DoctorCheck $check): string => $check->id, app(ShippingDoctor::class)->run());
}

it('resolves the doctor from the container with the registered providers', function (): void {
    app(DoctorCheckProviders::class)->add(HealthyDoctorProvider::class);

    expect(containerDoctorIds())->toContain('healthy.provider');
});

it('resolves the doctor with no registered providers', function (): void {
    expect(app(ShippingDoctor::class)->run())->not->toBeEmpty();
});

it('reports a provider that fails to build and still runs the next one', function (): void {
    $providers = app(DoctorCheckProviders::class);
    $providers->add(BrokenDoctorProvider::class);
    $providers->add(HealthyDoctorProvider::class);

    $checks = app(ShippingDoctor::class)->run();
    $broken = array_values(array_filter($checks, static fn (DoctorCheck $check): bool => $check->id === 'core.doctor_provider.BrokenDoctorProvider'));

    expect($broken)->toHaveCount(1)
        ->and($broken[0]->passed)->toBeFalse()
        ->and($broken[0]->severity)->toBe(DoctorSeverity::Error)
        ->and($broken[0]->message)->toContain('RuntimeException')->not->toContain('sk-synthetic-secret-123')
        ->and(containerDoctorIds())->toContain('healthy.provider');
});

it('registers each provider class once', function (): void {
    // A fresh registry: in a host, installed carrier packages have already added their own.
    $providers = new DoctorCheckProviders;
    $providers->add(HealthyDoctorProvider::class);
    $providers->add(HealthyDoctorProvider::class);

    expect($providers->classes())->toBe([HealthyDoctorProvider::class]);
});
