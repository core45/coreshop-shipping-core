<?php

declare(strict_types=1);

namespace Core45\Shipping\Console;

use Core45\Shipping\Doctor\DoctorCheck;
use Core45\Shipping\Doctor\DoctorSeverity;
use Core45\Shipping\Doctor\ShippingDoctor;
use Illuminate\Console\Command;

final class ShippingDoctorCommand extends Command
{
    protected $signature = 'shipping:doctor {--json : Print a single JSON object and nothing else}';

    protected $description = 'Check that shipping-core and the registered shipping handlers are installed correctly';

    public function handle(ShippingDoctor $doctor): int
    {
        $checks = $doctor->run();
        $ok = ShippingDoctor::isOk($checks);

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'ok' => $ok,
                'checks' => array_map(static fn (DoctorCheck $check): array => [
                    'id' => $check->id,
                    'passed' => $check->passed,
                    'severity' => $check->severity->value,
                    'message' => $check->message,
                    'file' => $check->file,
                    'anchor' => $check->anchor,
                    'fix' => $check->fix,
                    'install_section' => $check->installSection,
                ], $checks),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return $ok ? self::SUCCESS : self::FAILURE;
        }

        $failed = 0;

        foreach ($checks as $check) {
            $label = $check->passed ? 'PASS' : ($check->severity === DoctorSeverity::Error ? 'FAIL' : 'WARN');
            $this->line("[{$label}] {$check->id}: {$check->message}");

            if ($check->passed) {
                continue;
            }

            $failed++;

            foreach (['file' => $check->file, 'anchor' => $check->anchor, 'fix' => $check->fix, 'install' => $check->installSection] as $name => $value) {
                if ($value !== null) {
                    $this->line("       {$name}: {$value}");
                }
            }
        }

        $this->line(sprintf('%d checks, %d not passed. %s', count($checks), $failed, $ok ? 'OK' : 'FAILED'));

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
