<?php

namespace App\Services\Migrations;

use App\Enums\MigrationLockReason;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStatementStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationTargetState;
use App\Models\MigrationRun;
use App\Models\MigrationStatementExecution;
use App\Models\MigrationStep;
use App\Models\MigrationTarget;
use App\Services\Metrics\MetricsRecorder;
use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Every state change of migration management goes through here (ADR-031).
 *
 * Each change is one conditional UPDATE: the row moves only if it still is in
 * the state the caller expects, and the number of affected rows says who won.
 * There is no "read, then write", so two workers, two approvals or a worker
 * and the reaper can never both claim the same thing. A method returns false
 * when it lost the race and the row was left alone; it throws
 * InvalidMigrationTransition when the move is not in the graph at all.
 *
 * Nothing here is driver specific (no partial index, no advisory lock): the
 * application database may be SQLite. Cache locks are not part of correctness.
 *
 * The model instance passed in is refreshed after a successful change.
 */
class MigrationStateMachine
{
    /*
    |--------------------------------------------------------------------------
    | Target: the (project, connection) pair
    |--------------------------------------------------------------------------
    */

    /**
     * Open a run on its target: the pair must be ready (or locked, for a retry
     * run) and hold no run. Only one of several concurrent claims succeeds.
     * The state itself changes later, in startTarget().
     */
    public function claimTarget(MigrationTarget $target, MigrationRun $run): bool
    {
        $this->assertSamePair($target, $run);

        $states = [MigrationTargetState::Ready];

        // A retry is how a dba resolves a lock: its run may open on a locked pair.
        if ($run->retry_of_run_id !== null) {
            $states[] = MigrationTargetState::Locked;
        }

        return $this->updateTarget(
            $target,
            MigrationTarget::query()
                ->whereKey($target->id)
                ->whereNull('active_run_id')
                ->whereIn('state', $this->values($states)),
            ['active_run_id' => $run->id],
        );
    }

    /**
     * Let go of a run that never started (rejected, cancelled). The state is
     * left as it is: a retry run's pair stays locked.
     */
    public function releaseTarget(MigrationTarget $target, MigrationRun $run): bool
    {
        $this->assertSamePair($target, $run);

        return $this->updateTarget(
            $target,
            MigrationTarget::query()
                ->whereKey($target->id)
                ->where('active_run_id', $run->id)
                ->whereIn('state', $this->values([MigrationTargetState::Ready, MigrationTargetState::Locked])),
            ['active_run_id' => null],
        );
    }

    /** The claimed run starts executing: ready (or locked, for a retry) to running. */
    public function startTarget(MigrationTarget $target, MigrationRun $run): bool
    {
        $this->assertSamePair($target, $run);

        $from = [MigrationTargetState::Ready, MigrationTargetState::Locked];
        $this->assertTargetMove($from, MigrationTargetState::Running);

        return $this->updateTarget(
            $target,
            MigrationTarget::query()
                ->whereKey($target->id)
                ->where('active_run_id', $run->id)
                ->whereIn('state', $this->values($from)),
            ['state' => MigrationTargetState::Running, ...$this->unlocked()],
        );
    }

    /**
     * The run ended without leaving the target in doubt, or was stopped with
     * proof that nothing changed: running back to ready, the run released.
     */
    public function finishTarget(MigrationTarget $target, MigrationRun $run): bool
    {
        $this->assertSamePair($target, $run);
        $this->assertTargetMove([MigrationTargetState::Running], MigrationTargetState::Ready);

        return $this->updateTarget(
            $target,
            MigrationTarget::query()
                ->whereKey($target->id)
                ->where('active_run_id', $run->id)
                ->where('state', MigrationTargetState::Running->value),
            ['state' => MigrationTargetState::Ready, 'active_run_id' => null, ...$this->unlocked()],
        );
    }

    /** A failed or interrupted migration stops the run and locks the pair until a dba resolves it. */
    public function lockTarget(MigrationTarget $target, MigrationRun $run, MigrationLockReason $reason, ?MigrationStep $step = null): bool
    {
        $this->assertSamePair($target, $run);
        $this->assertTargetMove([MigrationTargetState::Running], MigrationTargetState::Locked);

        return $this->updateTarget(
            $target,
            MigrationTarget::query()
                ->whereKey($target->id)
                ->where('active_run_id', $run->id)
                ->where('state', MigrationTargetState::Running->value),
            [
                'state' => MigrationTargetState::Locked,
                'active_run_id' => null,
                'locked_reason' => $reason,
                'locked_step_id' => $step?->id,
                'locked_at' => now(),
            ],
        );
    }

    /** A dba lifts the lock: locked to ready. Not while a retry run holds the pair. */
    public function unlockTarget(MigrationTarget $target): bool
    {
        $this->assertTargetMove([MigrationTargetState::Locked], MigrationTargetState::Ready);

        return $this->updateTarget(
            $target,
            MigrationTarget::query()
                ->whereKey($target->id)
                ->whereNull('active_run_id')
                ->where('state', MigrationTargetState::Locked->value),
            ['state' => MigrationTargetState::Ready, ...$this->unlocked()],
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Run
    |--------------------------------------------------------------------------
    */

    /**
     * Move a run from one of the expected statuses to a new one. started_at is
     * stamped when it starts running and finished_at when it reaches a final
     * status, unless the caller supplies them. A run that reaches a final status
     * is counted for /metrics.
     *
     * @param  MigrationRunStatus|list<MigrationRunStatus>  $from
     * @param  array<string, mixed>  $attributes  further columns written in the same statement
     */
    public function transitionRun(MigrationRun $run, MigrationRunStatus|array $from, MigrationRunStatus $to, array $attributes = []): bool
    {
        $from = is_array($from) ? $from : [$from];

        foreach ($from as $status) {
            if (! $status->canTransitionTo($to)) {
                throw InvalidMigrationTransition::between('run', $status, $to);
            }
        }

        if ($to === MigrationRunStatus::Running) {
            $attributes += ['started_at' => now()];
        }

        if ($to->isFinal()) {
            $attributes += ['finished_at' => now()];
        }

        $claimed = MigrationRun::query()
            ->whereKey($run->id)
            ->whereIn('status', $this->values($from))
            ->update([...$attributes, 'status' => $to, 'updated_at' => now()]);

        // Only the caller that moved the row counts it; inside a transaction the recorder waits for the commit.
        if ($claimed > 0) {
            app(MetricsRecorder::class)->migrationRunFinished($to);
        }

        return $this->settled($run, $claimed);
    }

    /*
    |--------------------------------------------------------------------------
    | Step
    |--------------------------------------------------------------------------
    */

    /**
     * The worker claims a pending step. It wins only if the target is running
     * and holds this step's run, so a step of a stopped or released run is
     * never picked up. A second delivery of the same job gets false and ends.
     */
    public function claimStep(MigrationStep $step, string $workerId, int $leaseSeconds): bool
    {
        $claimed = MigrationStep::query()
            ->whereKey($step->id)
            ->where('status', MigrationStepStatus::Pending->value)
            ->whereIn('run_id', function ($query) {
                $query->select('migration_runs.id')
                    ->from('migration_runs')
                    ->join('migration_targets', function ($join) {
                        $join->on('migration_targets.project_id', '=', 'migration_runs.project_id')
                            ->on('migration_targets.connection_id', '=', 'migration_runs.connection_id');
                    })
                    ->where('migration_targets.state', MigrationTargetState::Running->value)
                    ->whereColumn('migration_targets.active_run_id', 'migration_runs.id');
            })
            ->update([
                'status' => MigrationStepStatus::Running,
                'worker_id' => $workerId,
                'started_at' => now(),
                'heartbeat_at' => now(),
                'lease_expires_at' => now()->addSeconds($leaseSeconds),
                'updated_at' => now(),
            ]);

        return $this->settled($step, $claimed);
    }

    /**
     * Move a step from one of the expected statuses to a new one. finished_at
     * is stamped when the step reaches an outcome, unless the caller supplies it.
     *
     * @param  MigrationStepStatus|list<MigrationStepStatus>  $from
     * @param  array<string, mixed>  $attributes  further columns written in the same statement
     */
    public function transitionStep(MigrationStep $step, MigrationStepStatus|array $from, MigrationStepStatus $to, array $attributes = []): bool
    {
        $from = is_array($from) ? $from : [$from];

        foreach ($from as $status) {
            if (! $status->canTransitionTo($to)) {
                throw InvalidMigrationTransition::between('step', $status, $to);
            }
        }

        if (in_array($to, [MigrationStepStatus::Applied, MigrationStepStatus::NotApplied, MigrationStepStatus::Partial, MigrationStepStatus::Unknown], true)) {
            $attributes += ['finished_at' => now()];
        }

        $claimed = MigrationStep::query()
            ->whereKey($step->id)
            ->whereIn('status', $this->values($from))
            ->update([...$attributes, 'status' => $to, 'updated_at' => now()]);

        return $this->settled($step, $claimed);
    }

    /**
     * A rollback run took this applied migration back: it leaves the ledger
     * and counts as pending again. False when it was not in the ledger.
     */
    public function markRolledBack(MigrationStep $step): bool
    {
        $claimed = MigrationStep::query()
            ->whereKey($step->id)
            ->whereIn('status', $this->values(MigrationStepStatus::ledgerStatuses()))
            ->whereNull('rolled_back_at')
            ->update(['rolled_back_at' => now(), 'updated_at' => now()]);

        return $this->settled($step, $claimed);
    }

    /*
    |--------------------------------------------------------------------------
    | Statement
    |--------------------------------------------------------------------------
    */

    /**
     * Record the intent to run a statement, before it is sent to the target.
     *
     * The step is checked and the row written in one transaction that starts
     * with a conditional UPDATE: the step must still be running or committing,
     * be owned by this worker and hold an unexpired lease. That UPDATE takes
     * the step's row lock and refreshes its heartbeat, so a reaper that
     * reclaims the step cannot slip in between the check and the record: it
     * waits, then sees the `started` row and classifies it. The unique
     * (step, ordinal) key makes a second record of the same statement
     * impossible, so no statement is ever run twice.
     *
     * @throws InvalidMigrationTransition when the step is not running for this worker, its lease ran out, or the statement is already recorded
     */
    public function beginStatement(MigrationStep $step, int $ordinal, string $workerId): MigrationStatementExecution
    {
        try {
            return DB::transaction(function () use ($step, $ordinal, $workerId) {
                $owned = MigrationStep::query()
                    ->whereKey($step->id)
                    ->whereIn('status', $this->values([MigrationStepStatus::Running, MigrationStepStatus::Committing]))
                    ->where('worker_id', $workerId)
                    ->where('lease_expires_at', '>', now())
                    ->update(['heartbeat_at' => now(), 'updated_at' => now()]);

                if ($owned === 0) {
                    throw InvalidMigrationTransition::stepNotRunning($step->id);
                }

                $execution = new MigrationStatementExecution;
                $execution->forceFill([
                    'step_id' => $step->id,
                    'ordinal' => $ordinal,
                    'status' => MigrationStatementStatus::Started,
                    'started_at' => now(),
                ])->save();

                return $execution;
            });
        } catch (UniqueConstraintViolationException) {
            throw InvalidMigrationTransition::statementAlreadyRecorded($step->id, $ordinal);
        }
    }

    /**
     * Record what became of a statement. finished_at is stamped unless supplied.
     *
     * @param  MigrationStatementStatus|list<MigrationStatementStatus>  $from
     * @param  array<string, mixed>  $attributes  affected_rows, duration_ms, error_message, ...
     */
    public function transitionStatement(MigrationStatementExecution $execution, MigrationStatementStatus|array $from, MigrationStatementStatus $to, array $attributes = []): bool
    {
        $from = is_array($from) ? $from : [$from];

        foreach ($from as $status) {
            if (! $status->canTransitionTo($to)) {
                throw InvalidMigrationTransition::between('statement', $status, $to);
            }
        }

        $attributes += ['finished_at' => now()];

        $claimed = MigrationStatementExecution::query()
            ->whereKey($execution->id)
            ->whereIn('status', $this->values($from))
            ->update([...$attributes, 'status' => $to, 'updated_at' => now()]);

        return $this->settled($execution, $claimed);
    }

    /*
    |--------------------------------------------------------------------------
    | Internals
    |--------------------------------------------------------------------------
    */

    /**
     * @param  Builder<MigrationTarget>  $query  the conditions of the move
     * @param  array<string, mixed>  $attributes
     */
    private function updateTarget(MigrationTarget $target, Builder $query, array $attributes): bool
    {
        $claimed = $query->update([
            ...$attributes,
            'version' => DB::raw('version + 1'),
            'updated_at' => now(),
        ]);

        return $this->settled($target, $claimed);
    }

    /** @return array{locked_reason: null, locked_step_id: null, locked_at: null} */
    private function unlocked(): array
    {
        return ['locked_reason' => null, 'locked_step_id' => null, 'locked_at' => null];
    }

    /** @param  list<MigrationTargetState>  $from */
    private function assertTargetMove(array $from, MigrationTargetState $to): void
    {
        foreach ($from as $state) {
            if (! $state->canTransitionTo($to)) {
                throw InvalidMigrationTransition::between('target', $state, $to);
            }
        }
    }

    private function assertSamePair(MigrationTarget $target, MigrationRun $run): void
    {
        if ($target->project_id !== $run->project_id || $target->connection_id !== $run->connection_id) {
            throw new InvalidArgumentException('The run does not belong to this migration target.');
        }
    }

    /**
     * @param  iterable<BackedEnum>  $enums
     * @return list<int|string>
     */
    private function values(iterable $enums): array
    {
        $values = [];

        foreach ($enums as $enum) {
            $values[] = $enum->value;
        }

        return $values;
    }

    private function settled(Model $model, int $affected): bool
    {
        if ($affected === 0) {
            return false;
        }

        $model->refresh();

        return true;
    }
}
