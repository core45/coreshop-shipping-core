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
