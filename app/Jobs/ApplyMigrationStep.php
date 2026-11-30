<?php

namespace App\Jobs;

use App\Models\MigrationStep;
use App\Services\Doctor\Checks\QueueTimingCheck;
use App\Services\Migrations\MigrationExecutor;
use App\Services\Migrations\MigrationReaper;
use App\Support\ExecutionTimeout;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use Throwable;

/**
 * Runs one migration of an approved run on its target (ADR-031).
 *
 * `tries = 1`: a delivery that dies is never run again by the queue. A second
 * delivery of the same step, or a copy that arrives after the step moved on,
 * finds the step no longer pending and ends without touching the target; the
 * executor's conditional claim is what guarantees it, `retry_after` (longer
 * than every job timeout) only keeps it from happening in the first place.
 *
 * The timeout is the migration's own, never above the ceiling; the worker's
 * --timeout is the ceiling plus ten seconds, so this one always cuts first.
 */
class ApplyMigrationStep implements ShouldQueue
{
    use Queueable;

    /** Seconds a step waits for the connection's migration slot before it looks again. */
    public const SLOT_RETRY_DELAY = 10;

    public int $tries = 1;

    public int $timeout;

    public bool $deleteWhenMissingModels = true;

    private static ?string $workerId = null;

    public function __construct(public MigrationStep $step)
    {
        $this->onConnection(QueueTimingCheck::MIGRATIONS_CONNECTION)->onQueue('migrations');
        $this->timeout = ExecutionTimeout::forMigration($step->timeout_seconds, (int) config('queryproxy.migrations.timeout', ExecutionTimeout::MIGRATION_DEFAULT));
    }

    public function handle(MigrationExecutor $executor): void
    {
        if (! $executor->execute($this->step, self::workerId())) {
            $this->requeue(self::SLOT_RETRY_DELAY);
        }
    }

    /**
     * The queue gave up on this job (timeout, or an exception that left the
     * step half-done). A step this worker left `running` is settled right away,
     * the same way the reaper would after its lease ran out (R3, ADR-031): the
     * hook never leaves a step to be run again, it only classifies it.
     */
    public function failed(?Throwable $exception = null): void
    {
        app(MigrationReaper::class)->settleAfterJobFailure($this->step, self::workerId());
    }

    /**
     * Identifies this worker process on the steps it claims: host, process id
     * and a boot uuid, so a restarted process never mistakes itself for the one
     * that died.
     */
    public static function workerId(): string
    {
        return self::$workerId ??= (string) gethostname().':'.getmypid().':'.Str::uuid();
    }

    /**
     * Start again after $delay seconds with a fresh copy and drop this one.
     * release() would count as an attempt, and with tries = 1 the next pick-up
     * would be failed as having exceeded them (see ExecuteQueryRequest::requeue()).
     */
    public function requeue(int $delay): void
    {
        $copy = new self($this->step);
        $copy->onConnection($this->connection)->onQueue($this->queue)->delay($delay);

        dispatch($copy);

        $this->job?->delete();
    }
}
