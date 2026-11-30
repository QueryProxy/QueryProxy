<?php

namespace Tests\Integration\Migrations;

use App\Enums\MigrationStatementStatus;
use App\Models\MigrationStatementExecution;
use App\Models\MigrationStep;
use Symfony\Component\Process\Process;

/**
 * Runs one migration step in a child process (step_process.php) that opens the
 * same throwaway application database as the test, so the test can kill the
 * "worker" from outside, or have it kill itself at a chosen moment.
 */
final class StepProcess
{
    public static function start(MigrationStep $step, string $killAt = '', float $timeout = 120): Process
    {
        $command = [PHP_BINARY, '-d', 'memory_limit=256M', base_path('tests/Integration/Migrations/step_process.php'), (string) $step->id];

        if ($killAt !== '') {
            $command[] = $killAt;
        }

        $process = new Process($command, base_path(), [
            'APP_ENV' => 'testing',
            'APP_KEY' => (string) config('app.key'),
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => (string) config('database.connections.it_app.database'),
            'DB_URL' => '',
        ]);

        $process->setTimeout($timeout)->start();

        return $process;
    }

    /** Wait until the worker has recorded a statement as started and the target session id is stored. */
    public static function waitUntilStatementRuns(MigrationStep $step, Process $process, float $seconds = 30): bool
    {
        $deadline = microtime(true) + $seconds;

        do {
            usleep(100_000);

            $running = MigrationStatementExecution::query()
                ->where('step_id', $step->id)
                ->where('status', MigrationStatementStatus::Started->value)
                ->exists() && MigrationStep::query()->whereKey($step->id)->whereNotNull('backend_pid')->exists();
        } while (! $running && $process->isRunning() && microtime(true) < $deadline);

        return $running;
    }

    public static function waitForExit(Process $process, float $seconds = 30): bool
    {
        $deadline = microtime(true) + $seconds;

        while ($process->isRunning() && microtime(true) < $deadline) {
            usleep(50_000);
        }

        return ! $process->isRunning();
    }

    /** SIGKILL from outside: no cleanup of any kind. */
    public static function kill(Process $process): void
    {
        $process->signal(9);
        self::waitForExit($process, 10);
    }

    public static function describe(Process $process): string
    {
        return trim($process->getOutput().$process->getErrorOutput());
    }
}
