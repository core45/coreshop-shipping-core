<?php

declare(strict_types=1);

namespace Core45\Shipping\Contracts;

use Core45\Shipping\Doctor\DoctorCheck;

/**
 * A source of shipping:doctor checks that does not depend on a registered handler. Tag the
 * implementing class with DoctorCheckProviders::add() from boot() to have its checks run after
 * the core checks and before the handlers' diagnose().
 */
interface ProvidesDoctorChecks
{
    /**
     * @return list<DoctorCheck>
     */
    public function doctorChecks(): array;
}
