<?php

declare(strict_types=1);

namespace Core45\Shipping\Doctor;

use Core45\Shipping\Contracts\ProvidesDoctorChecks;

/**
 * Registry of ProvidesDoctorChecks classes. A carrier package calls
 * app(DoctorCheckProviders::class)->add(MyDoctor::class) from boot(); shipping:doctor resolves
 * each class on its own, so one broken provider never hides the others.
 */
final class DoctorCheckProviders
{
    /** @var list<class-string<ProvidesDoctorChecks>> */
    private array $classes = [];

    /**
     * @param  class-string<ProvidesDoctorChecks>  $class
     */
    public function add(string $class): void
    {
        if (!in_array($class, $this->classes, true)) {
            $this->classes[] = $class;
        }
    }

    /**
     * @return list<class-string<ProvidesDoctorChecks>>
     */
    public function classes(): array
    {
        return $this->classes;
    }
}
