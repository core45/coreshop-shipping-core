<?php

declare(strict_types=1);

namespace Core45\Shipping\Console;

use Core45\Shipping\Doctor\DoctorCheck;
use Core45\Shipping\Doctor\DoctorSeverity;
use Core45\Shipping\Doctor\ShippingDoctor;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

final class ShippingDoctorCommand extends Command
{
    protected $signature = 'shipping:doctor {--json : Print a single JSON object and nothing else}';

    protected $description = 'Check that shipping-core and the registered shipping handlers are installed correctly';

    public function handle(ShippingDoctor $doctor): int
    {
        $checks = $doctor->run();
        $ok = ShippingDoctor::isOk($checks);

        if ($this->option('json')) {
            $this->raw(json_encode([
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
            ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return $ok ? self::SUCCESS : self::FAILURE;
        }

        $warnings = 0;
        $errors = 0;

        foreach ($checks as $check) {
            $label = $check->passed ? 'PASS' : ($check->severity === DoctorSeverity::Error ? 'FAIL' : 'WARN');
            $this->raw("[{$label}] {$check->id}: {$check->message}");

            if ($check->passed) {
                continue;
            }

            if ($check->severity === DoctorSeverity::Error) {
                $errors++;
            } else {
                $warnings++;
            }

            foreach (['file' => $check->file, 'anchor' => $check->anchor, 'fix' => $check->fix, 'install' => $check->installSection] as $name => $value) {
                if ($value !== null) {
                    $this->raw("       {$name}: {$value}");
                }
            }
        }

        $this->raw(sprintf('%d checks: %d passed, %d warning%s, %d error%s. %s', count($checks), count($checks) - $warnings - $errors, $warnings, $warnings === 1 ? '' : 's', $errors, $errors === 1 ? '' : 's', $ok ? 'OK' : 'FAILED'));

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    private function raw(string $text): void
    {
        $this->output->writeln($text, OutputInterface::OUTPUT_RAW);
    }
}
