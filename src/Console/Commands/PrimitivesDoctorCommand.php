<?php

declare(strict_types=1);

namespace Nvl\Primitives\Console\Commands;

use Illuminate\Console\Command;
use Nvl\Primitives\Services\PrimitivesDoctor;

/**
 * Reports Primitives dependency, configuration, and binding readiness without mutation.
 */
final class PrimitivesDoctorCommand extends Command
{
    protected $signature = 'nvl:primitives:doctor
        {--strict : Treat warnings as failures}
        {--format=text : Output format: text or json}
        {--json : Output JSON (shorthand for --format=json)}';

    protected $description = 'Inspect NVL Primitives dependencies, configuration, and bindings';

    /**
     * Render every readiness check and return the appropriate exit code.
     */
    public function handle(PrimitivesDoctor $doctor): int
    {
        $format = $this->option('json') ? 'json' : $this->option('format');

        if (! in_array($format, ['text', 'json'], true)) {
            $this->error('The --format option must be text or json.');

            return self::INVALID;
        }

        $checks = $doctor->inspect();
        $strict = (bool) $this->option('strict');
        $failed = collect($checks)->contains(
            static fn (array $check): bool => ! $check['passed']
                && ($check['severity'] === 'error' || ($strict && $check['severity'] === 'warning')),
        );

        if ($format === 'json') {
            $this->line((string) json_encode([
                'healthy' => ! $failed,
                'checks' => $checks,
            ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            foreach ($checks as $check) {
                $this->line(sprintf(
                    '[%s] %s: %s',
                    $check['passed'] ? 'PASS' : strtoupper($check['severity']),
                    $check['key'],
                    $check['message'],
                ));
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
