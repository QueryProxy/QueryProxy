<?php

namespace App\Services\Migrations;

use App\Enums\AuditEvent;
use App\Enums\MigrationRunKind;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationTargetState;
use App\Models\MigrationRun;
use App\Models\MigrationStep;
use App\Models\MigrationTarget;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * How a dba lifts the lock of a migration target (ADR-031, K-4). There are
 * four ways, none of them automatic:
 *
 *  - mark as applied (markApplied): the dba states that the migration that
 *    locked the target is in place after all. The step becomes
 *    `resolved_applied` and enters the ledger (a rollback step takes its
 *    migration out of it), and the target is ready again.
 *  - unlock a proven one (unlockProvenApplied): the step was recorded as
 *    `applied` by the reaper, from proof on the target or from its own
 *    records, but the rest of its run did not execute, so the target stayed
 *    locked. The dba acknowledges that and the target is ready again; the
 *    ledger is not touched, it is already right.
 *  - retry: a new run that needs approval, opened by
 *    MigrationRunService::requestRetry().
 *  - withdraw the migration: when it was not applied, its script is at fault
 *    and it is taken back by MigrationAuthoringService::withdraw(), which
 *    calls unlockForWithdrawal() for every target that waits on it.
 *
 * Every action starts by reading the target row under a lock and checking that
 * it is still locked by the very step the dba was shown, holds no run (a retry
 * run that is waiting for its approval holds it) and that the step is in the
 * state the action needs. Each change after that is a conditional UPDATE of
 * MigrationStateMachine, so two dbas acting at once cannot both win. Only a dba
 * of the team (or a system admin) may resolve; a developer, the requester of
 * the failed run included, may not.
 *
 * Errors: permission is an AuthorizationException; state is a ValidationException
 * keyed `target` or `step`.
 */
class MigrationResolutionService
{
    public function __construct(
        private readonly MigrationStateMachine $machine,
        private readonly MigrationLedger $ledger,
    ) {}

    /**
     * "Mark as applied": a failed or doubtful migration is in place.
     *
     * @throws AuthorizationException
     * @throws ValidationException when the target is not locked by a step that was left in doubt, or a retry run holds it
     */
    public function markApplied(MigrationTarget $target, User $dba, ?string $note = null): MigrationStep
    {
        Gate::forUser($dba)->authorize('resolve', [MigrationRun::class, $target]);
        $note = $this->cleanNote($note);

        return DB::transaction(function () use ($target, $dba, $note): MigrationStep {
            $step = $this->lockedStep($target);

            if (! $step->status->locksTarget()) {
                throw ValidationException::withMessages(['step' => 'The migration that locked this target is already recorded as applied; unlock the target instead.']);
            }

            $previous = $step->status;

            if (! $this->machine->transitionStep($step, $previous, MigrationStepStatus::ResolvedApplied, [
                'resolved_by' => $dba->id,
                'resolved_at' => now(),
            ])) {
                throw ValidationException::withMessages(['step' => 'This migration was resolved by someone else.']);
            }

            $run = $step->run;

            // A rollback that is in place takes its migration out of the ledger, as a rollback that finished would.
            if ($run->kind === MigrationRunKind::Rollback) {
                $taken = $this->ledger->stepsQuery($target)->reorder()
                    ->where('migration_steps.migration_id', $step->migration_id)
                    ->first();

                if ($taken === null || ! $this->machine->markRolledBack($taken)) {
                    throw ValidationException::withMessages(['step' => 'The migration this rollback was to take back is not in the ledger.']);
                }
            }

            $this->unlock($target);

            $team = $target->project->team;

            audit()->record(AuditEvent::MigrationStepResolved, team: $team, actor: $dba, connection: $target->connection, metadata: [
                'run_id' => $run->id,
                'project_id' => $target->project_id,
                'step_id' => $step->id,
                'migration_id' => $step->migration_id,
                'sequence' => $step->sequence,
                'kind' => $run->kind->value,
                'previous_outcome' => $previous->value,
                ...($note !== null ? ['note' => $note] : []),
            ]);

            $this->recordUnlock($target, $dba, $step, 'marked_applied');

            return $step;
        });
    }

    /**
     * "Proven as applied: unlock". The target stayed locked although the
     * migration that locked it is in the ledger.
     *
     * @throws AuthorizationException
     * @throws ValidationException when the step is not one the reaper recorded as applied, or a retry run holds the target
     */
    public function unlockProvenApplied(MigrationTarget $target, User $dba): MigrationStep
    {
        Gate::forUser($dba)->authorize('resolve', [MigrationRun::class, $target]);

        return DB::transaction(function () use ($target, $dba): MigrationStep {
            $step = $this->lockedStep($target);

            if ($step->status !== MigrationStepStatus::Applied) {
                throw ValidationException::withMessages(['step' => 'The migration that locked this target was not proven applied; mark it as applied or retry it.']);
            }

            $this->unlock($target);
            $this->recordUnlock($target, $dba, $step, 'proven_applied');

            return $step;
        });
    }

    /**
     * Lift the lock of a target whose migration is being withdrawn. Only for
     * MigrationAuthoringService::withdraw(), which calls it inside its
     * transaction, holding the target row, after it has checked that the
     * actor may resolve the target and that the step was not applied.
     *
     * @throws ValidationException when the target is no longer locked and free
     */
    public function unlockForWithdrawal(MigrationTarget $target, User $dba, MigrationStep $step): void
    {
        $this->unlock($target);
        $this->recordUnlock($target, $dba, $step, 'withdrawn');
    }

    /**
     * The step that locked the target, read with the target row locked. The row
     * is held until the transaction ends, so what is checked here stays true.
     *
     * @throws ValidationException
     */
    private function lockedStep(MigrationTarget $target): MigrationStep
    {
        $current = MigrationTarget::query()->lockForUpdate()->find($target->id);

        if ($current === null || $current->state !== MigrationTargetState::Locked) {
            throw ValidationException::withMessages(['target' => 'This target is not locked.']);
        }

        if ($current->active_run_id !== null) {
            throw ValidationException::withMessages(['target' => 'A retry run is open on this target; cancel it or let it be decided first.']);
        }

        $step = $current->locked_step_id === null ? null : MigrationStep::query()->find($current->locked_step_id);

        if ($step === null) {
            throw ValidationException::withMessages(['target' => 'The step that locked this target is not known.']);
        }

        return $step;
    }

    /** @throws ValidationException */
    private function unlock(MigrationTarget $target): void
    {
        if (! $this->machine->unlockTarget($target)) {
            throw ValidationException::withMessages(['target' => 'The target could not be unlocked; a run was opened on it meanwhile.']);
        }
    }

    private function recordUnlock(MigrationTarget $target, User $dba, MigrationStep $step, string $via): void
    {
        audit()->record(AuditEvent::MigrationTargetUnlocked, team: $target->project->team, actor: $dba, connection: $target->connection, metadata: [
            'project_id' => $target->project_id,
            'step_id' => $step->id,
            'run_id' => $step->run_id,
            'via' => $via,
        ]);
    }

    /** @throws ValidationException */
    private function cleanNote(?string $note): ?string
    {
        $note = $note === null || trim($note) === '' ? null : trim($note);

        if ($note !== null && mb_strlen($note) > MigrationRunService::MAX_NOTE_LENGTH) {
            throw ValidationException::withMessages(['note' => 'The note may not be longer than '.MigrationRunService::MAX_NOTE_LENGTH.' characters.']);
        }

        return $note;
    }
}
