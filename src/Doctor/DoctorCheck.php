<?php

declare(strict_types=1);

namespace Core45\Shipping\Doctor;

/**
 * One result line of shipping:doctor. A failing check tells an agent exactly what to fix:
 * the file, a grep anchor inside it, the required change and the INSTALL.md section to read.
 */
final readonly class DoctorCheck
{
    /**
     * @param  string  $id  Stable machine id of the check, e.g. 'inpost.api_token'.
     * @param  bool  $passed  Whether the shop satisfies the check.
     * @param  DoctorSeverity  $severity  How serious a failure is.
     * @param  string  $message  Human-readable result.
     * @param  string|null  $file  File to change, relative to the project root: a path only, never with a :line suffix.
     * @param  string|null  $anchor  Text to grep for inside that file.
     * @param  string|null  $fix  The change required.
     * @param  string|null  $installSection  INSTALL.md section to read.
     */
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
