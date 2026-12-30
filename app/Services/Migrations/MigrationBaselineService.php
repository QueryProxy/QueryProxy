<?php

namespace App\Services\Migrations;

use App\Enums\AuditEvent;
use App\Enums\MigrationRunKind;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationTargetState;
use App\Models\MigrationRun;
use App\Models\MigrationStep;
use App\Models\MigrationTarget;
use App\Models\ProjectMigration;
use App\Models\User;
use App\Services\Metrics\MetricsRecorder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Baseline (ADR-031): on a target whose ledger is empty, a dba states that the
 * migrations up to a chosen number are already in place, without running them.
 *
 * Nothing is sent to the target. The run is written as `succeeded` with kind
 * `baseline` and its steps directly as `resolved_applied`, in one transaction;
 * none of it walks the state machine's graph. The state machine is used for one
 * thing only: the target is claimed for the duration of the transaction, so a
 * run cannot open on it and a second baseline cannot start while this one reads
 * the ledger. The claim is released before the transaction ends.
 */
class MigrationBaselineService
{
    public function __construct(
        private readonly MigrationLedger $ledger,
        private readonly MigrationStateMachine $machine,
    ) {}

    /**
     * @param  int  $throughSequence  the number of a published migration; it and every published migration below it are marked applied
     *
     * @throws AuthorizationException when the actor may not baseline the project
     * @throws ValidationException when the target is not ready, its ledger is not empty, or the number is not a published migration
     */
    public function baseline(MigrationTarget $target, int $throughSequence, User $actor, ?string $note = null): MigrationRun
    {
        $project = $target->project;

        Gate::forUser($actor)->authorize('baseline', $project);

        $note = $note === null || trim($note) === '' ? null : trim($note);

        if ($note !== null && mb_strlen($note) > 1000) {
            throw ValidationException::withMessages(['note' => 'The note may not be longer than 1000 characters.']);
        }

        return DB::transaction(function () use ($target, $project, $throughSequence, $actor, $note) {
            // Written first so the claim has a run id to hold; it exists only if the transaction commits.
            $run = new MigrationRun([
                'project_id' => $target->project_id,
                'connection_id' => $target->connection_id,
                'kind' => MigrationRunKind::Baseline,
                'from_sequence' => 1,
                'to_sequence' => $throughSequence,
                'requested_by' => $actor->id,
                'note' => $note,
            ]);
            $run->forceFill([
                'status' => MigrationRunStatus::Succeeded,
                'started_at' => now(),
                'finished_at' => now(),
            ])->save();

            // The claim is the first read-or-write on the target row of this
            // transaction: it succeeds only on a ready target that holds no run.
            if (! $this->machine->claimTarget($target, $run)) {
                throw ValidationException::withMessages(['target' => 'A baseline needs a target that is ready: it has a run open, is running or is locked.']);
            }

            if (! $this->ledger->isEmpty($target)) {
                throw ValidationException::withMessages(['target' => 'The ledger of this target is not empty; a baseline is possible only before anything is applied.']);
            }

            // Locked, so a withdraw that is in flight commits first and its migration is
            // no longer read as published.
            $migrations = ProjectMigration::query()
                ->lockForUpdate()
                ->published()
                ->where('project_id', $target->project_id)
                ->where('sequence', '<=', $throughSequence)
                ->orderBy('sequence')
                ->get();

            if ($migrations->isEmpty() || $migrations->last()->sequence !== $throughSequence) {
                throw ValidationException::withMessages(['sequence' => 'Choose the number of a published migration of this project.']);
            }

            $run->forceFill(['from_sequence' => $migrations->first()->sequence])->save();

            foreach ($migrations as $migration) {
                $step = new MigrationStep([
                    'run_id' => $run->id,
                    'migration_id' => $migration->id,
                    'sequence' => $migration->sequence,
                    'checksum' => $migration->checksum,
                    'tx_mode' => $migration->tx_mode,
                ]);
                $step->forceFill([
                    'status' => MigrationStepStatus::ResolvedApplied,
                    'resolved_by' => $actor->id,
                    'resolved_at' => now(),
                ])->save();
            }

            $this->machine->releaseTarget($target, $run);

            // Written as succeeded, not moved there by the state machine, so it is counted here (after the commit).
            app(MetricsRecorder::class)->migrationRunFinished(MigrationRunStatus::Succeeded);

            audit()->record(AuditEvent::MigrationBaselined, team: $project->team, actor: $actor, connection: $target->connection, metadata: [
                'project_id' => $project->id,
                'project' => $project->name,
                'run_id' => $run->id,
                'through_sequence' => $throughSequence,
                'migrations' => $migrations->count(),
                ...($note !== null ? ['note' => $note] : []),
            ]);

            return $run->refresh();
        });
    }

    /** Whether the target could take a baseline right now (for the UI; the baseline itself re-checks). */
    public function isPossible(MigrationTarget $target): bool
    {
        return $target->state === MigrationTargetState::Ready
            && $target->active_run_id === null
            && $this->ledger->isEmpty($target);
    }
}
