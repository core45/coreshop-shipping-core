<?php

declare(strict_types=1);

namespace Core45\Shipping\Doctor;

/**
 * One result line of shipping:doctor. A failing check tells an agent exactly what to fix:
 * the file, a grep anchor inside it, the required change and the INSTALL.md section to read.
 */
final readonly class DoctorCheck
{
    public function __construct(
        public string $id,
        public bool $passed,
        public DoctorSeverity $severity,
        public string $message,
        public ?string $file = null,
        public ?string $anchor = null,
        public ?string $fix = null,
        public ?string $installSection = null,
    ) {}
}
