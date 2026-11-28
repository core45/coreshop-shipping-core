<?php

declare(strict_types=1);

namespace Core45\Shipping\Doctor;

enum DoctorSeverity: string
{
    /** A failing check of this severity makes shipping:doctor exit non-zero. */
    case Error = 'error';

    /** Reported, but never fails the run. */
    case Warning = 'warning';
}
