<?php

namespace App\Services\Migrations;

use App\Enums\AuditEvent;
use App\Enums\DbDriver;
use App\Enums\MigrationLockReason;
use App\Enums\MigrationRunKind;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStatementStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationTargetState;
use App\Enums\MigrationTxMode;
use App\Models\Connection;
use App\Models\MigrationRun;
use App\Models\MigrationStatementExecution;
use App\Models\MigrationStep;
use App\Models\MigrationTarget;
use App\Services\Approvals\ApprovalNotifier;
use App\Services\Execution\BackendCanceller;
use App\Services\Migrations\Contracts\DispatchesMigrationSteps;
use App\Services\Sql\SqlInspector;
use App\Support\ProcessDeadline;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Settles the steps whose worker is gone (ADR-031, K-4; design "Migration
 * yönetimi — yürütme modeli", section 6), and nudges a run whose chain broke.
 *
 * A step is orphaned while it is `running` or `committing` and
 *
 *  - R1: the target no longer has the session it recorded and its heartbeat is
 *    two minutes old (the worker keeps a target session for the whole
 *    migration; no session means the worker or the connection died), or
 *  - R2: its lease ran out (the worker is dead, though a statement may still
 *    run on the target), or
 *  - R3: the job's failed() hook says so (settleAfterJobFailure()): a job that
 *    failed with its step still open settles it at once instead of waiting. A
 *    job that ran out of time loses its process instead (ApplyMigrationStep),
 *    and its step is left to R1 / R2.
 *
 * What the reaper does to the target is only stop and read: it ends or cancels
 * the recorded session and asks pg_xact_status what became of a transaction. It
 * never runs a migration statement. What it decides:
 *
 *  - PostgreSQL transaction, xid recorded: committed -> applied (the proof goes
 *    to the audit trail), aborted -> not_applied, still in progress -> look
 *    again next minute, the server no longer knows -> unknown. No xid: nothing
 *    was sent, not_applied.
 *  - Anything else (MySQL, MariaDB, PostgreSQL outside a transaction): the
 *    statement that was running is `unknown`; with none running the statements
 *    that succeeded stay applied (partial), or are all of them (applied, the
 *    records are the proof), or there are none (not_applied).
 *  - A rollback step that is proved applied also takes its migration out of the
 *    ledger, as the worker would have.
 *  - A step of a retry run whose earlier attempt ended `unknown` stays `unknown`
 *    instead of not_applied or partial, until there is proof that the earlier
 *    attempt was not applied (MigrationResume::keepEarlierDoubt()). A commit of
 *    the retry proved by pg_xact_status is applied all the same.
 *
 * Whatever the outcome, the run ends failed and the target is locked, even when
 * the step is proved applied: the remaining migrations did not run, and a person
 * should see that. A worker that comes back later finds the step settled, writes
 * nothing over it and leaves a `migration.late_completion` audit entry.
 *
 * Every step of it is a conditional UPDATE. Before anything is decided the step
 * is fenced (its lease is cut to the past, guarded by the heartbeat it was
 * judged on): MigrationStateMachine::beginStatement() refuses a step whose lease
 * is out, so the worker cannot start another statement after the judgement.
 *
 * R4 re-dispatches the next step of a run that holds its target and has no active
 * step, after two minutes of silence: a `running` run whose steps so far were all
 * applied, or a `queued` run whose first job was lost before it claimed its step
 * (the worker was killed, or the application database could not be written). The
 * claim is conditional, so a copy of the job that turns up twice is harmless; it
 * is throttled so a backlog is not met with a new copy every minute. A stop asked
 * for is honoured by the job itself, so it gets one dispatch of its own that the
 * throttle of an earlier one does not hold back. Nothing is handed out while
 * another step holds the connection's migration slot: a job waiting for the slot
 * puts itself back on the queue for as long as that takes, so every further copy
 * would stay there with it. A job that really was lost is found once the slot
 * is free.
 *
 * A target that accepts a connection and never answers cannot be bounded from
 * inside this process, so `migrations:reap` and the failed() hook of a job put
 * a deadline on what they ask about each step, see underDeadline().
 *
 * Every completed pass leaves a heartbeat in the cache, so queryproxy:doctor
 * can tell a running reaper from a stopped one.
 */
class MigrationReaper
{
    /** Seconds of silence after which a step without a target session counts as orphaned (R1) and a run as stuck (R4). */
    public const SILENCE = 120;

    public const HEARTBEAT_KEY = 'queryproxy:migration-reaper:heartbeat';

    /** Seconds without a completed pass before the reaper counts as stopped (three missed runs). */
    public const HEARTBEAT_STALE_AFTER = 180;

    private const REDISPATCH_THROTTLE_SECONDS = 600;

    /** Seconds the failed() hook of a job waits for the target before its process is ended (underDeadline()). */
    private const FAILURE_DEADLINE_SECONDS = 60;

    /** How long a connection is left alone after a pass was ended while asking its target. */
    private const UNANSWERED_BACKOFF_SECONDS = 600;

    /** After terminating a PostgreSQL backend: how often, and how long between looks, to see it gone. */
    private const TERMINATE_LOOKS = 10;

    private const TERMINATE_PAUSE_MICROSECONDS = 200_000;

    private const SETTLED = 'settled';

    private const DEFERRED = 'deferred';

    private const SKIPPED = 'skipped';

    public function __construct(
        private readonly MigrationStateMachine $machine,
        private readonly ConnectionMigrationSlot $slots,
        private readonly BackendCanceller $canceller,
        private readonly DispatchesMigrationSteps $dispatcher,
        private readonly MigrationLedger $ledger,
        private readonly SqlInspector $inspector,
        /** A test gives the container a shorter one. */
        private readonly int $failureDeadline = self::FAILURE_DEADLINE_SECONDS,
    ) {}

    /**
     * One pass: wake the stuck runs, then settle the orphaned steps. In that
     * order, because waking asks no target anything: a pass that is ended at a
     * frozen one has done it already.
     *
     * @param  int|null  $stepDeadline  seconds one step may wait for its target before the process is ended (underDeadline()); only for a process that runs nothing but the reaper
     * @return array{settled: int, deferred: int, redispatched: int}
     */
    public function reap(?int $stepDeadline = null): array
    {
        $redispatched = $this->redispatchStuckRuns();

        $settled = 0;
        $deferred = 0;

        $candidates = MigrationStep::query()
            ->whereIn('status', [MigrationStepStatus::Running->value, MigrationStepStatus::Committing->value])
            ->where(function ($query) {
                $query->whereNull('lease_expires_at')
                    ->orWhere('lease_expires_at', '<', now())
                    ->orWhereNull('heartbeat_at')
                    ->orWhere('heartbeat_at', '<', now()->subSeconds(self::SILENCE));
            })
            ->orderBy('id')
            ->get();

        foreach ($candidates as $step) {
            try {
                $result = $this->settleOrphan($step, force: false, source: 'reaper', deadline: $stepDeadline);
            } catch (Throwable $e) {
                Log::error('The migration reaper failed on a step; it looks again next minute.', [
                    'step_id' => $step->id,
                    'exception' => $e::class,
                    'message' => $e->getMessage(),
                ]);

                $result = self::DEFERRED;
            }

            $settled += $result === self::SETTLED ? 1 : 0;
            $deferred += $result === self::DEFERRED ? 1 : 0;
        }

        $this->beat();

        return ['settled' => $settled, 'deferred' => $deferred, 'redispatched' => $redispatched];
    }

    /** Seconds since the last completed pass, or null when there is none (or the cache is unreadable). */
    public static function heartbeatAgeInSeconds(): ?int
    {
        try {
            $beat = Cache::get(self::HEARTBEAT_KEY);
        } catch (Throwable) {
            return null;
        }

        return is_numeric($beat) ? max(0, now()->getTimestamp() - (int) $beat) : null;
    }

    /** Written after the work, so a pass that dies half-way leaves no sign of life. */
    private function beat(): void
    {
        try {
            Cache::put(self::HEARTBEAT_KEY, now()->getTimestamp(), self::HEARTBEAT_STALE_AFTER * 5);
        } catch (Throwable $e) {
            // The pass is done; only queryproxy:doctor will not hear of it.
            Log::warning('The migration reaper could not record its heartbeat.', ['exception' => $e::class]);
        }
    }

    /**
     * R3: the step's job failed (an exception that left the step running, or a
     * delivery after its attempt was spent). When it is this very worker's step
     * the worker is giving up and the step is settled at once; another worker's
     * step goes through the ordinary rules. Never throws: it runs inside the
     * queue's failure handler.
     */
    public function settleAfterJobFailure(MigrationStep $step, string $failingWorkerId): void
    {
        try {
            $current = MigrationStep::query()->find($step->id);

            if ($current === null) {
                return;
            }

            // The queue has dropped the job by now, so losing this worker to a frozen target runs nothing twice.
            $this->settleOrphan($current, force: $current->worker_id === $failingWorkerId, source: 'job_failed', deadline: $this->failureDeadline);
        } catch (Throwable $e) {
            Log::error('Settling a migration step after its job failed did not work; the reaper looks again.', [
                'step_id' => $step->id,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | One orphaned step
    |--------------------------------------------------------------------------
    */

    private function settleOrphan(MigrationStep $step, bool $force, string $source, ?int $deadline = null): string
    {
        $step = MigrationStep::query()->find($step->id);

        if ($step === null || ! in_array($step->status, [MigrationStepStatus::Running, MigrationStepStatus::Committing], true)) {
            return self::SKIPPED;
        }

        $run = $step->run;
        $connection = $run->connection;
        $target = $run->target();

        // Everything that asks the target; the outcome is written after it, outside the deadline.
        $examined = $this->underDeadline($connection, $deadline, function () use ($step, $run, $connection, $force): string|array {
            if (! $force && ! $this->isOrphaned($step, $connection)) {
                return self::SKIPPED;
            }

            if (! $this->fence($step, $force)) {
                // The worker wrote to the step after it was judged: it is alive.
                return self::SKIPPED;
            }

            $mode = $this->txMode($step, $run, $connection);
            $session = $this->stopSession($step, $connection, $mode);
            $decision = $this->decide($step, $run, $connection, $mode);

            return $decision === null ? self::DEFERRED : ['mode' => $mode, 'session' => $session, 'decision' => $decision];
        });

        if (is_string($examined)) {
            return $examined;
        }

        ['mode' => $mode, 'session' => $session, 'decision' => $decision] = $examined;

        $settled = $this->write($step, $run, $target, $connection, $decision, $session, $source, $mode);

        if (! $settled) {
            return self::SKIPPED;
        }

        $this->announce(function () use ($run, $target): void {
            if ($target !== null) {
                ApprovalNotifier::targetLocked($target->fresh(), $run->fresh());
            }

            ApprovalNotifier::runFinished($run->fresh());
        });

        return self::SETTLED;
    }

    /**
     * Run what asks the target about a step, under a deadline when the caller
     * has a process it may lose (`migrations:reap`, or a queue worker in the
     * failed() hook of a job).
     *
     * A frozen target ends the process (ProcessDeadline). At most the fence has
     * been written by then, so the next pass judges the step from the same
     * records. The mark left in the cache keeps the following passes away from
     * that connection for a while, so they get to everything else.
     *
     * @template T
     *
     * @param  Closure(): T  $examine
     * @return T|string DEFERRED when the connection is marked
     */
    private function underDeadline(?Connection $connection, ?int $deadline, Closure $examine): mixed
    {
        if ($connection === null || $deadline === null || $deadline < 1 || ! function_exists('pcntl_alarm')) {
            return $examine();
        }

        $mark = 'migration-reaper:asking:'.$connection->id;

        // A cache that cannot be written costs the mark, never the settlement.
        if (! rescue(fn () => Cache::add($mark, true, self::UNANSWERED_BACKOFF_SECONDS), true)) {
            Log::warning('A migration target did not answer an earlier pass of the reaper in time, or another pass is asking it now; its steps wait.', ['connection_id' => $connection->id]);

            return self::DEFERRED;
        }

        try {
            return ProcessDeadline::run($deadline, $examine);
        } finally {
            rescue(fn () => Cache::forget($mark));
        }
    }

    /** R2 (lease out) or R1 (heartbeat silent and the recorded session gone from the target). */
    private function isOrphaned(MigrationStep $step, ?Connection $connection): bool
    {
        if ($step->lease_expires_at === null || $step->lease_expires_at->isPast()) {
            return true;
        }

        $silent = $step->heartbeat_at === null || $step->heartbeat_at->lt(now()->subSeconds(self::SILENCE));

        if (! $silent || $connection === null || $step->backend_pid === null) {
            return false;
        }

        return $this->canceller->sessionExists($connection, $step->backend_pid, $step->backend_session) === false;
    }

    /**
     * Cut the lease to the past, only if the step still carries the heartbeat it
     * was judged on (a worker that wrote in the meantime wins). The UPDATE takes
     * the step's row lock, so a statement record the worker is writing is either
     * seen by the classification below or refused for its expired lease.
     */
    private function fence(MigrationStep $step, bool $force): bool
    {
        $query = MigrationStep::query()
            ->whereKey($step->id)
            ->whereIn('status', [MigrationStepStatus::Running->value, MigrationStepStatus::Committing->value]);

        if (! $force) {
            $heartbeat = $step->getRawOriginal('heartbeat_at');
            $heartbeat === null ? $query->whereNull('heartbeat_at') : $query->where('heartbeat_at', $heartbeat);
        }

        return $query->update(['lease_expires_at' => now()->subSecond(), 'updated_at' => now()]) > 0;
    }

    /**
     * Stop what still runs on the target for this step: a PostgreSQL transaction
     * is ended (nothing can commit it any more), any other statement is cancelled.
     *
     * @return 'gone'|'alive'|'unknown' what is known about the session afterwards
     */
    private function stopSession(MigrationStep $step, ?Connection $connection, ?MigrationTxMode $mode): string
    {
        if ($connection === null || $step->backend_pid === null) {
            return 'unknown';
        }

        $exists = $this->canceller->sessionExists($connection, $step->backend_pid, $step->backend_session);

        if ($exists === null) {
            return 'unknown';
        }

        if ($exists === false) {
            return 'gone';
        }

        if ($mode === MigrationTxMode::Transactional && $connection->driver === DbDriver::Pgsql) {
            $this->canceller->terminate($connection, $step->backend_pid, $step->backend_session);

            for ($look = 0; $look < self::TERMINATE_LOOKS; $look++) {
                if ($this->canceller->sessionExists($connection, $step->backend_pid, $step->backend_session) === false) {
                    return 'gone';
                }

                usleep(self::TERMINATE_PAUSE_MICROSECONDS);
            }

            return 'alive';
        }

        // The statement may or may not have stopped by the time this returns; the outcome is `unknown` either way.
        $this->canceller->cancel($connection, $step->backend_pid, $step->backend_session);

        return $this->canceller->sessionExists($connection, $step->backend_pid, $step->backend_session) === false ? 'gone' : 'alive';
    }

    /**
     * What this attempt shows, read against the attempt it retries. `rolledBack`
     * speaks of this attempt's own transaction, whatever is then said of the step.
     *
     * @return array{outcome: MigrationStepStatus, reason: MigrationLockReason, message: string|null, xid: string|null, proof: string|null, started: MigrationStatementExecution|null, rolledBack: bool}|null null: ask again next minute
     */
    private function decide(MigrationStep $step, MigrationRun $run, ?Connection $connection, ?MigrationTxMode $mode): ?array
    {
        $statements = MigrationStatementExecution::query()->where('step_id', $step->id)->orderBy('ordinal')->get();
        $verdict = $this->classify($step, $run, $connection, $mode, $statements);

        if ($verdict === null) {
            return null;
        }

        $rolledBack = $mode === MigrationTxMode::Transactional && $verdict['outcome'] === MigrationStepStatus::NotApplied;

        return [...$this->withEarlierAttempt($step, $connection, $verdict), 'rolledBack' => $rolledBack];
    }

    /**
     * @param  array{outcome: MigrationStepStatus, reason: MigrationLockReason, message: string|null, xid: string|null, proof: string|null, started: MigrationStatementExecution|null}  $verdict
     * @return array{outcome: MigrationStepStatus, reason: MigrationLockReason, message: string|null, xid: string|null, proof: string|null, started: MigrationStatementExecution|null}
     */
    private function withEarlierAttempt(MigrationStep $step, ?Connection $connection, array $verdict): array
    {
        // Only an applied verdict comes without a message, and no earlier doubt changes that one.
        if ($verdict['message'] === null) {
            return $verdict;
        }

        [$outcome, $message] = MigrationResume::keepEarlierDoubt($step, $verdict['outcome'], $verdict['message'], $connection, $this->canceller);

        if ($message === $verdict['message']) {
            return $verdict;
        }

        return [...$verdict, 'outcome' => $outcome, 'reason' => MigrationLockReason::Unknown, 'message' => $message];
    }

    /**
     * What this attempt alone shows.
     *
     * @param  Collection<int, MigrationStatementExecution>  $statements
     * @return array{outcome: MigrationStepStatus, reason: MigrationLockReason, message: string|null, xid: string|null, proof: string|null, started: MigrationStatementExecution|null}|null null: ask again next minute
     */
    private function classify(MigrationStep $step, MigrationRun $run, ?Connection $connection, ?MigrationTxMode $mode, Collection $statements): ?array
    {
        $started = $statements->first(fn (MigrationStatementExecution $statement) => $statement->status === MigrationStatementStatus::Started);
        $succeeded = $statements->filter(fn (MigrationStatementExecution $statement) => $statement->status === MigrationStatementStatus::Succeeded)->count();
        $note = $this->concurrentlyNote($step, $run);

        if ($mode === null) {
            // Which way the script ran is not known (a rollback step carries none, and the script cannot be read
            // any more): nothing can be said about what is on the target.
            return $this->verdict(MigrationStepStatus::Unknown, MigrationLockReason::Unknown, 'The worker stopped and how the migration was run could not be established; whether it took effect could not be established.');
        }

        if ($mode === MigrationTxMode::Transactional) {
            if ($step->pg_xid === null) {
                // The xid is stored before the first statement is recorded: with none, no statement was sent.
                return $statements->isEmpty()
                    ? $this->verdict(MigrationStepStatus::NotApplied, MigrationLockReason::Interrupted, 'The worker stopped before the first statement was sent; nothing was run on the target.')
                    : $this->verdict(MigrationStepStatus::Unknown, MigrationLockReason::Unknown, 'The worker stopped and the transaction id of the migration was not recorded; whether it took effect could not be established.');
            }

            if ($connection === null) {
                return $this->verdict(MigrationStepStatus::Unknown, MigrationLockReason::Unknown, 'The worker stopped and the target is no longer reachable by QueryProxy; whether the transaction committed could not be established.', xid: $step->pg_xid);
            }

            $status = $this->canceller->transactionStatus($connection, $step->pg_xid);

            return match ($status) {
                BackendCanceller::XACT_COMMITTED => $this->verdict(MigrationStepStatus::Applied, MigrationLockReason::Interrupted, null, xid: $step->pg_xid, proof: 'pg_xact_status'),
                BackendCanceller::XACT_ABORTED => $this->verdict(MigrationStepStatus::NotApplied, MigrationLockReason::Interrupted, 'The worker stopped before the transaction committed; the target rolled it back.', xid: $step->pg_xid, proof: 'pg_xact_status'),
                BackendCanceller::XACT_UNKNOWN => $this->verdict(MigrationStepStatus::Unknown, MigrationLockReason::Unknown, 'The worker stopped and the target no longer knows what became of the transaction; whether it committed could not be established.', xid: $step->pg_xid),
                // Still in progress (the session is being ended), or the target could not be asked: look again.
                default => null,
            };
        }

        if ($started !== null) {
            return $this->verdict(MigrationStepStatus::Unknown, MigrationLockReason::Unknown, "The worker stopped while statement {$started->ordinal} was running; whether it took effect could not be established.{$note}", started: $started);
        }

        if ($succeeded > 0) {
            // Every statement of the script is recorded as succeeded and none is running: the migration is fully
            // on the target, only its own outcome was never written. The records are the proof.
            $total = $this->statementCount($step, $run, $connection);

            if ($total !== null && $succeeded >= $total) {
                return $this->verdict(MigrationStepStatus::Applied, MigrationLockReason::Interrupted, null, proof: 'statements');
            }

            return $this->verdict(MigrationStepStatus::Partial, MigrationLockReason::Interrupted, "The worker stopped after {$succeeded} statement(s) took effect and before the next was sent.{$note}");
        }

        return $this->verdict(MigrationStepStatus::NotApplied, MigrationLockReason::Interrupted, 'The worker stopped before the first statement was sent; nothing was run on the target.');
    }

    /**
     * @return array{outcome: MigrationStepStatus, reason: MigrationLockReason, message: string|null, xid: string|null, proof: string|null, started: MigrationStatementExecution|null}
     */
    private function verdict(MigrationStepStatus $outcome, MigrationLockReason $reason, ?string $message, ?string $xid = null, ?string $proof = null, ?MigrationStatementExecution $started = null): array
    {
        return ['outcome' => $outcome, 'reason' => $reason, 'message' => $message, 'xid' => $xid, 'proof' => $proof, 'started' => $started];
    }

    /**
     * Write the verdict in one application-database transaction: step, its
     * statements, run, target, slot and audit together. False when the step had
     * already been settled by someone else.
     *
     * @param  array{outcome: MigrationStepStatus, reason: MigrationLockReason, message: string|null, xid: string|null, proof: string|null, started: MigrationStatementExecution|null, rolledBack: bool}  $decision
     */
    private function write(MigrationStep $step, MigrationRun $run, ?MigrationTarget $target, ?Connection $connection, array $decision, string $session, string $source, ?MigrationTxMode $mode): bool
    {
        $outcome = $decision['outcome'];

        return DB::transaction(function () use ($step, $run, $target, $connection, $decision, $session, $source, $outcome, $mode): bool {
            // A committing step can only end as applied, not applied or unknown.
            $from = array_values(array_filter(
                [MigrationStepStatus::Running, MigrationStepStatus::Committing],
                fn (MigrationStepStatus $status) => $status->canTransitionTo($outcome),
            ));

            $attributes = $decision['message'] !== null ? ['error_message' => $decision['message']] : [];

            if (! $this->machine->transitionStep($step, $from, $outcome, $attributes)) {
                return false;
            }

            $this->settleStatements($step, $decision['rolledBack']);

            if ($outcome === MigrationStepStatus::Applied && $run->kind === MigrationRunKind::Rollback) {
                $this->takeOutOfLedger($step);
            }

            $this->machine->transitionRun($run, [MigrationRunStatus::Queued, MigrationRunStatus::Running], MigrationRunStatus::Failed);

            if ($target !== null && ! $this->machine->lockTarget($target, $run, $decision['reason'], $step)) {
                Log::warning('The target of a settled migration step was not running that run; it was not locked again.', ['step_id' => $step->id]);
            }

            // A statement may still run on the target (the session is alive, or nobody could say): the slot
            // stays held, and the next migration takes it over once its lease has run out.
            if ($session === 'gone') {
                $this->slots->release($step->id);
            }

            $this->audit($step, $run, $connection, $decision, $session, $source, $mode);

            return true;
        });
    }

    /**
     * A rollback step that is proved applied took its migration back: the apply
     * step that put it in the ledger leaves the ledger, exactly as when the
     * worker itself records the rollback (MigrationExecutor::settleApplied).
     */
    private function takeOutOfLedger(MigrationStep $step): void
    {
        $target = MigrationTarget::query()
            ->where('project_id', $step->run->project_id)
            ->where('connection_id', $step->run->connection_id)
            ->first();

        $taken = $target === null ? null : $this->ledger->stepsQuery($target)->reorder()
            ->where('migration_steps.migration_id', $step->migration_id)
            ->first();

        if ($taken === null || ! $this->machine->markRolledBack($taken)) {
            Log::warning('The migration a rollback took back was not found in the ledger.', ['step_id' => $step->id]);
        }
    }

    /** Statement records follow this attempt: inside a transaction that was rolled back nothing "succeeded", otherwise a statement that was running is unknown. */
    private function settleStatements(MigrationStep $step, bool $rolledBack): void
    {
        $statements = MigrationStatementExecution::query()->where('step_id', $step->id)->get();

        foreach ($statements as $statement) {
            if ($statement->status === MigrationStatementStatus::Started) {
                $to = $rolledBack ? MigrationStatementStatus::RolledBack : MigrationStatementStatus::Unknown;

                $this->machine->transitionStatement($statement, MigrationStatementStatus::Started, $to);

                continue;
            }

            if ($statement->status === MigrationStatementStatus::Succeeded && $rolledBack) {
                $this->machine->transitionStatement($statement, MigrationStatementStatus::Succeeded, MigrationStatementStatus::RolledBack);
            }
        }
    }

    /** @param  array{outcome: MigrationStepStatus, reason: MigrationLockReason, message: string|null, xid: string|null, proof: string|null, started: MigrationStatementExecution|null, rolledBack: bool}  $decision */
    private function audit(MigrationStep $step, MigrationRun $run, ?Connection $connection, array $decision, string $session, string $source, ?MigrationTxMode $mode): void
    {
        $outcome = $decision['outcome'];
        $team = $run->project->team;

        $base = [
            'run_id' => $run->id,
            'project_id' => $run->project_id,
            'step_id' => $step->id,
        ];

        $detail = [
            ...$base,
            'migration_id' => $step->migration_id,
            'sequence' => $step->sequence,
            'tx_mode' => $mode?->value,
            'settled_by' => $source,
        ];

        $appliedStatements = MigrationStatementExecution::query()
            ->where('step_id', $step->id)
            ->where('status', MigrationStatementStatus::Succeeded->value)
            ->get()
            ->count();

        if ($outcome === MigrationStepStatus::Applied) {
            audit()->record(AuditEvent::MigrationStepVerified, team: $team, connection: $connection, metadata: [
                ...$detail,
                'proof' => $decision['proof'],
                'xid' => $decision['xid'],
            ], system: true);
        } elseif ($outcome === MigrationStepStatus::Unknown) {
            $unknown = $decision['started'];

            audit()->record(AuditEvent::MigrationStepUnknown, team: $team, connection: $connection, metadata: [
                ...$detail,
                'session' => $session,
                ...($unknown !== null ? ['statement' => $unknown->ordinal] : []),
                'applied_statements' => $appliedStatements,
                'error' => $decision['message'],
            ], system: true);
        } else {
            audit()->record(AuditEvent::MigrationStepFailed, team: $team, connection: $connection, metadata: [
                ...$detail,
                'outcome' => $outcome->value,
                'applied_statements' => $appliedStatements,
                ...($decision['proof'] !== null ? ['proof' => $decision['proof'], 'xid' => $decision['xid']] : []),
                'error' => $decision['message'],
            ], system: true);
        }

        audit()->record(AuditEvent::MigrationTargetLocked, team: $team, connection: $connection, metadata: [
            ...$base,
            'reason' => $decision['reason']->value,
        ], system: true);
    }

    /**
     * How the migration was run. A step carries it when it is published for apply;
     * a rollback step has none, because the worker decides it from the script when
     * it runs, so the script is classified again here. A step with a recorded xid
     * was a PostgreSQL transaction whatever else is known.
     */
    private function txMode(MigrationStep $step, MigrationRun $run, ?Connection $connection): ?MigrationTxMode
    {
        if ($step->tx_mode !== null) {
            return $step->tx_mode;
        }

        if ($step->pg_xid !== null) {
            return MigrationTxMode::Transactional;
        }

        $migration = $step->migration;

        if ($migration === null || $connection === null) {
            return null;
        }

        $script = (string) ($run->kind === MigrationRunKind::Rollback ? $migration->down_sql : $migration->up_sql);

        return trim($script) === '' ? null : $this->inspector->inspectMigration($script, $connection->driver)->txMode;
    }

    /** How many statements the step's script has, or null when that cannot be told. */
    private function statementCount(MigrationStep $step, MigrationRun $run, ?Connection $connection): ?int
    {
        $migration = $step->migration;

        if ($migration === null || $connection === null) {
            return null;
        }

        $script = (string) ($run->kind === MigrationRunKind::Rollback ? $migration->down_sql : $migration->up_sql);

        if (trim($script) === '') {
            return null;
        }

        $count = count($this->inspector->inspectMigration($script, $connection->driver)->statements);

        return $count > 0 ? $count : null;
    }

    /** A CONCURRENTLY statement that stopped midway can leave an INVALID index behind (K19). */
    private function concurrentlyNote(MigrationStep $step, MigrationRun $run): string
    {
        $migration = $step->migration;

        if ($migration === null || $run->connection?->driver !== DbDriver::Pgsql) {
            return '';
        }

        $script = (string) ($run->kind === MigrationRunKind::Rollback ? $migration->down_sql : $migration->up_sql);

        return preg_match('/\bCONCURRENTLY\b/i', $script) === 1
            ? ' A CONCURRENTLY statement that stopped midway can leave an INVALID index on the target; check for it and drop it before retrying.'
            : '';
    }

    /*
    |--------------------------------------------------------------------------
    | R4: a run that lost the job of its next step
    |--------------------------------------------------------------------------
    */

    /** @return int steps handed to the queue again */
    private function redispatchStuckRuns(): int
    {
        $redispatched = 0;

        $runs = MigrationRun::query()
            ->whereIn('status', [MigrationRunStatus::Queued->value, MigrationRunStatus::Running->value])
            ->get();

        foreach ($runs as $run) {
            try {
                $next = $this->stuckStep($run);

                // A job waiting for the connection's slot is alive and looks again every few seconds; a copy
                // would only join it. A stopped run's job needs no slot.
                if ($next === null || ($run->stop_requested_at === null && $this->slots->isTakenFrom($run->connection_id, $next->id))) {
                    continue;
                }

                $throttle = 'migration-reaper:redispatch:'.$next->id.($run->stop_requested_at === null ? '' : ':stop');

                if (! Cache::add($throttle, true, self::REDISPATCH_THROTTLE_SECONDS)) {
                    continue;
                }

                $this->dispatcher->dispatchStep($next);
                $redispatched++;

                Log::info('The migration reaper handed the next step of a quiet run to the queue again.', [
                    'run_id' => $run->id,
                    'step_id' => $next->id,
                    'run_status' => $run->status->value,
                ]);
            } catch (Throwable $e) {
                Log::error('The migration reaper could not wake a stuck run.', ['run_id' => $run->id, 'exception' => $e::class]);
            }
        }

        return $redispatched;
    }

    /**
     * The step to hand out again: the run holds its target, no step of it is
     * active, and it has been quiet for at least SILENCE seconds.
     *
     *  - `queued`: every step is still pending; quiet since the approval. The
     *    job starts the target before it claims, so the target may still be
     *    ready (locked, for a retry run) or already running.
     *  - `running`: the target is running and every step before the first
     *    pending one is applied; quiet since the last of them finished.
     */
    private function stuckStep(MigrationRun $run): ?MigrationStep
    {
        $target = $run->target();
        $queued = $run->status === MigrationRunStatus::Queued;

        if ($target === null || $target->active_run_id !== $run->id || (! $queued && $target->state !== MigrationTargetState::Running)) {
            return null;
        }

        $steps = $run->steps()->get();

        $next = $steps->first(fn (MigrationStep $step) => $step->status === MigrationStepStatus::Pending);

        if ($next === null || $steps->contains(fn (MigrationStep $step) => in_array($step->status, [MigrationStepStatus::Running, MigrationStepStatus::Committing], true))) {
            return null;
        }

        $before = $steps->filter(fn (MigrationStep $step) => $step->sequence < $next->sequence);

        // Only a queued run has nothing before its next step, and it has nothing but that.
        if ($queued !== $before->isEmpty() || $before->contains(fn (MigrationStep $step) => $step->status !== MigrationStepStatus::Applied)) {
            return null;
        }

        $quietSince = $queued
            ? $run->reviewed_at?->getTimestamp()
            : $before->max(fn (MigrationStep $step) => $step->finished_at?->getTimestamp() ?? 0);

        return $quietSince > 0 && $quietSince <= now()->subSeconds(self::SILENCE)->getTimestamp() ? $next : null;
    }

    /** Notifications never undo or fail an outcome that is already written. */
    private function announce(callable $notify): void
    {
        try {
            $notify();
        } catch (Throwable $e) {
            Log::error('Notifying about a settled migration step failed.', ['exception' => $e::class]);
        }
    }
}
