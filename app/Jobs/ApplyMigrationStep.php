<?php

namespace App\Jobs;

use App\Models\MigrationStep;
use App\Services\Doctor\Checks\QueueTimingCheck;
use App\Services\Migrations\MigrationExecutor;
use App\Services\Migrations\MigrationReaper;
use App\Support\ExecutionTimeout;
use App\Support\ProcessDeadline;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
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
 *
 * It is enforced by ProcessDeadline, a few seconds late, and not by Laravel's
 * handler: a call into a frozen target (connecting, preparing the session, a
 * statement, COMMIT or ROLLBACK) never returns, so a handler written in PHP
 * would never run and the one migration worker would be stuck for good. The
 * process ends instead, the supervisor starts a new one, and the reaper settles
 * the step from its records. The job stays reserved until `retry_after` and is
 * then failed for its spent attempt, never run again; failed() leaves a step
 * that was settled meanwhile alone. On PID 1 of a container there is no such
 * deadline (ProcessDeadline) and Laravel's handler stays in place.
 */
class ApplyMigrationStep implements ShouldQueue
{
    use Queueable;

    /** Seconds a step waits for the connection's migration slot before it looks again. */
    public const SLOT_RETRY_DELAY = 10;

    /**
     * Seconds past its timeout after which the process of a step that has not
     * returned is ended. Less than what the step's lease and `retry_after` add
     * to the timeout (30), so the process is gone before anybody else takes the
     * step for abandoned.
     */
    public const DEADLINE_GRACE = 5;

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
        if (getmypid() === 1) {
            Log::warning('The migration worker runs as process 1 of its container, where a step that hangs on a frozen target cannot be ended. Run it under an init process (docker run --init, `init: true` in Compose) or under supervisord.');
        }

        $handled = ProcessDeadline::run(
            $this->timeout + self::DEADLINE_GRACE,
            fn (): bool => $executor->execute($this->step, self::workerId()),
        );

        if (! $handled) {
            $this->requeue(self::SLOT_RETRY_DELAY);
        }
    }

    /**
     * The queue gave up on this job: an exception that left the step half-done,
     * or the second delivery of a job whose process was ended at its deadline
     * (on PID 1 also Laravel's timeout handler). A step this worker left
     * `running` is settled right away, another one by the reaper's rules (R3,
     * ADR-031): the hook never leaves a step to be run again, it only
     * classifies it.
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
