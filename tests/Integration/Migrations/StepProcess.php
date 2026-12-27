<?php

namespace Tests\Integration\Migrations;

use App\Enums\MigrationStatementStatus;
use App\Jobs\ApplyMigrationStep;
use App\Models\MigrationStatementExecution;
use App\Models\MigrationStep;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Runs one migration step in a child process (step_process.php) that opens the
 * same throwaway application database as the test, so the test can kill the
 * "worker" from outside, or have it kill itself at a chosen moment.
 *
 * worker() is the real thing instead, `queue:work` on the `migrations` queue,
 * and silentTarget() a target that stops answering it.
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

    /**
     * Put the job of a step on the queue for worker(). The model is queued
     * without the name of the test's own application database connection,
     * which the child process does not know.
     */
    public static function enqueue(MigrationStep $step): void
    {
        ApplyMigrationStep::dispatch($step->fresh()->setConnection(null));
    }

    /**
     * A `migrations` worker on the SQLite application database in $database that
     * exits after one job, started the way supervisord starts it. Its --timeout
     * is far away, so only the job's own limits apply. With $failureDeadline the
     * failed() hook of a job waits that long for its target instead of the
     * reaper's own 60 seconds (worker_process.php).
     */
    public static function worker(string $database, float $timeout = 60, ?int $failureDeadline = null): Process
    {
        $artisan = $failureDeadline === null
            ? [base_path('artisan')]
            : [base_path('tests/Integration/Migrations/worker_process.php'), (string) $failureDeadline];

        $process = new Process([PHP_BINARY, ...$artisan, 'queue:work', 'migrations', '--queue=migrations', '--tries=1', '--timeout=3610', '--max-jobs=1'], base_path(), [
            'APP_ENV' => 'testing',
            'APP_KEY' => (string) config('app.key'),
            // Never a cached configuration: it could name the developer's database.
            'APP_CONFIG_CACHE' => $database.'.no-config-cache.php',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $database,
            'DB_URL' => '',
            'DB_QUEUE_CONNECTION' => null,
            'QUEUE_CONNECTION' => 'database',
            'CACHE_STORE' => 'array',
            'MAIL_MAILER' => 'array',
            'LOG_CHANNEL' => 'stderr',
            'QUERYPROXY_MIGRATIONS_ENABLED' => 'true',
        ]);

        $process->setTimeout($timeout)->start();

        return $process;
    }

    /**
     * Wait for the worker to end by itself or by a signal; returns the signal, or null when it exited.
     *
     * @throws ProcessTimedOutException when it is still there at the end of its timeout: it hangs
     */
    public static function signalThatEnded(Process $worker): ?int
    {
        try {
            $worker->wait();
        } catch (ProcessSignaledException) {
            // What a deadline does.
        }

        return $worker->hasBeenSignaled() ? $worker->getTermSignal() : null;
    }

    /**
     * Start tests/Support/silent_target.php.
     *
     * @return array{0: Process, 1: int} the process and the port it listens on
     */
    public static function silentTarget(string ...$arguments): array
    {
        $process = new Process([PHP_BINARY, base_path('tests/Support/silent_target.php'), ...$arguments]);
        $process->start();
        $process->waitUntil(fn (string $type, string $output) => str_contains($output, "\n"));

        return [$process, (int) $process->getOutput()];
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
