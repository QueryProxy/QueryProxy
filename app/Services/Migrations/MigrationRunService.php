<?php

namespace App\Services\Migrations;

use App\Enums\AuditEvent;
use App\Enums\MigrationRunKind;
use App\Enums\MigrationTargetState;
use App\Models\MigrationRun;
use App\Models\MigrationStep;
use App\Models\MigrationTarget;
use App\Models\ProjectMigration;
use App\Models\User;
use App\Services\Approvals\ApprovalNotifier;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Opening an apply or rollback run on a target (ADR-031). The run is only a
 * request: nothing runs until MigrationRunApprovalService approves it.
 *
 * Opening takes the target first and the migrations after it, the same order
 * every other writer uses, so two writers can never wait on each other. The
 * run row is written first (the claim needs its id) and exists only if the
 * transaction commits. The claim is a conditional UPDATE of the target row
 * that wins only on a ready target that holds no run: a second open run, a
 * locked or running target and a baseline in flight are all refused by it.
 * It is the first write on the target row, so the rest of the transaction
 * reads a ledger that nobody else can change.
 *
 * Errors: permission is an AuthorizationException; state and business rules
 * are ValidationExceptions keyed `target`, `sequence`, `migration`, `down_sql`
 * or `note`.
 */
class MigrationRunService
{
    public const MAX_NOTE_LENGTH = 1000;

    public function __construct(
        private readonly MigrationStateMachine $machine,
        private readonly MigrationLedger $ledger,
    ) {}

    /**
     * Request that the pending migrations of the target be applied: a
     * contiguous range that starts at the first pending migration.
     *
     * @param  int|null  $throughSequence  the last migration of the range; every pending one when omitted
     *
     * @throws AuthorizationException when the requester may not open runs on the target
     * @throws ValidationException
     */
    public function requestApply(MigrationTarget $target, User $requester, ?int $throughSequence = null, ?string $note = null): MigrationRun
    {
        $this->authorizeRequest($target, $requester);
        $note = $this->cleanNote($note);

        $run = DB::transaction(function () use ($target, $requester, $throughSequence, $note) {
            $run = $this->open($target, MigrationRunKind::Apply, $requester, $note);

            $range = $this->pendingRange($target, $throughSequence);

            return $this->fix($run, $target, $requester, $range->first()->sequence, $range->last()->sequence, $note);
        });

        ApprovalNotifier::runSubmitted($run);

        return $run;
    }

    /**
     * The contiguous range of pending migrations a new apply run would cover,
     * checked under the claim of the target.
     *
     * @return Collection<int, ProjectMigration> never empty
     *
     * @throws ValidationException
     */
    private function pendingRange(MigrationTarget $target, ?int $throughSequence): Collection
    {
        $pending = $this->ledger->pending($target);

        if ($pending->isEmpty()) {
            throw ValidationException::withMessages(['migration' => 'Nothing is pending on this target: every published migration is applied.']);
        }

        $range = $throughSequence === null
            ? $pending
            : $pending->filter(fn (ProjectMigration $migration) => $migration->sequence <= $throughSequence)->values();

        if ($range->isEmpty() || ($throughSequence !== null && $range->last()->sequence !== $throughSequence)) {
            throw ValidationException::withMessages(['sequence' => 'Choose the number of a pending migration of this target.']);
        }

        $from = $range->first()->sequence;
        $to = $range->last()->sequence;

        // Locked, so a withdraw that is in flight commits first and its migration is no longer read as published.
        // The rows are read and counted here: PostgreSQL refuses FOR UPDATE together with an aggregate.
        $stillPublished = ProjectMigration::query()
            ->lockForUpdate()
            ->published()
            ->whereIn('id', $range->pluck('id'))
            ->pluck('id');

        if ($stillPublished->count() !== $range->count()) {
            throw ValidationException::withMessages(['migration' => 'A migration of the range is no longer published; request the run again.']);
        }

        // A range may not step over a migration that is already in the ledger.
        $skipped = $this->ledger->stepsQuery($target)->reorder()
            ->whereBetween('migration_steps.sequence', [$from, $to])
            ->exists();

        if ($skipped) {
            throw ValidationException::withMessages(['sequence' => 'The range would skip a migration that is already applied; migrations cannot be skipped.']);
        }

        return $range;
    }

    /**
     * Request that the migration applied last on the target be taken back by
     * its `down` script. Only the last one: an earlier migration cannot be
     * rolled back while a later one is in place.
     *
     * @throws AuthorizationException when the requester may not open runs on the target
     * @throws ValidationException when nothing is applied, or the migration has no down script
     */
    public function requestRollback(MigrationTarget $target, User $requester, ?string $note = null): MigrationRun
    {
        $this->authorizeRequest($target, $requester);
        $note = $this->cleanNote($note);

        $run = DB::transaction(function () use ($target, $requester, $note) {
            $run = $this->open($target, MigrationRunKind::Rollback, $requester, $note);

            $last = $this->ledger->lastApplied($target);

            if ($last === null) {
                throw ValidationException::withMessages(['migration' => 'Nothing is applied on this target, so there is nothing to roll back.']);
            }

            $migration = ProjectMigration::query()->lockForUpdate()->find($last->migration_id);

            if ($migration === null || trim((string) $migration->down_sql) === '') {
                throw ValidationException::withMessages(['down_sql' => 'The migration applied last has no down script; it cannot be rolled back.']);
            }

            return $this->fix($run, $target, $requester, $last->sequence, $last->sequence, $note);
        });

        ApprovalNotifier::runSubmitted($run);

        return $run;
    }

    /**
     * Resolve a locked target by retrying the migration that locked it (K-4):
     * a new run, opened on the locked pair and approved like any other. It
     * covers the failed migration and the rest of the run that was interrupted
     * (or, for a rollback, the same migration again). A migration that runs
     * statement by statement resumes at the first statement not recorded as
     * succeeded; see MigrationResume and the executor.
     *
     * Only a dba (or a system admin) retries: it is the dba's resolution of the
     * lock, not a new request. The pair is claimed first, so a "mark as
     * applied" or an unlock racing with it loses.
     *
     * @param  int|null  $throughSequence  the last migration of an apply retry; retryEnd() of the interrupted run when omitted
     *
     * @throws AuthorizationException when the user may not resolve the target
     * @throws ValidationException when the target is not locked by a migration that can be retried
     */
    public function requestRetry(MigrationTarget $target, User $dba, ?int $throughSequence = null, ?string $note = null): MigrationRun
    {
        Gate::forUser($dba)->authorize('resolve', [MigrationRun::class, $target]);
        $note = $this->cleanNote($note);

        $run = DB::transaction(function () use ($target, $dba, $throughSequence, $note) {
            $current = MigrationTarget::query()->find($target->id);
            $locked = $current?->state === MigrationTargetState::Locked && $current->active_run_id === null && $current->locked_step_id !== null
                ? MigrationStep::query()->find($current->locked_step_id)
                : null;

            if ($locked === null) {
                throw ValidationException::withMessages(['target' => 'Only a locked target that holds no open run can be retried.']);
            }

            if (! $locked->status->locksTarget()) {
                throw ValidationException::withMessages(['target' => 'The migration that locked this target is recorded as applied; unlock the target instead of retrying.']);
            }

            $previous = $locked->run;

            if ($previous->kind === MigrationRunKind::Baseline) {
                throw ValidationException::withMessages(['target' => 'A baseline run cannot be retried.']);
            }

            $run = $this->open($target, $previous->kind, $dba, $note, $previous);

            // The claim holds the row now: what locked the pair must still be what was read.
            if (MigrationTarget::query()->find($target->id)?->locked_step_id !== $locked->id) {
                throw ValidationException::withMessages(['target' => 'The lock of this target changed; look at it again.']);
            }

            [$from, $to] = $previous->kind === MigrationRunKind::Rollback
                ? $this->rollbackRange($target, $locked)
                : $this->retryRange($target, $locked, $throughSequence ?? $this->retryEnd($target, $previous));

            $resume = $this->resumePoint($locked);

            $run = $this->fix($run, $target, $dba, $from, $to, $note, ['retry_of_run_id' => $previous->id]);

            audit()->record(AuditEvent::MigrationRunRetried, team: $target->project->team, actor: $dba, connection: $target->connection, metadata: [
                'run_id' => $run->id,
                'project_id' => $run->project_id,
                'retry_of_run_id' => $previous->id,
                'step_id' => $locked->id,
                'migration_id' => $locked->migration_id,
                'sequence' => $locked->sequence,
                'previous_outcome' => $locked->status->value,
                ...($resume > 1 ? ['resume_ordinal' => $resume] : []),
            ]);

            return $run;
        });

        ApprovalNotifier::runSubmitted($run);

        return $run;
    }

    /**
     * Where an apply retry of the interrupted run ends unless told otherwise:
     * its last migration that is still pending. The ones after the locking
     * migration can be withdrawn while the target is locked.
     */
    public function retryEnd(MigrationTarget $target, MigrationRun $interrupted): int
    {
        return $this->ledger->pending($target, $interrupted->to_sequence)->last()?->sequence ?? $interrupted->to_sequence;
    }

    /**
     * The range of a retried rollback: the same migration, which must still be
     * the one applied last and still have its down script.
     *
     * @return array{0: int, 1: int}
     *
     * @throws ValidationException
     */
    private function rollbackRange(MigrationTarget $target, MigrationStep $locked): array
    {
        $last = $this->ledger->lastApplied($target);

        if ($last === null || $last->migration_id !== $locked->migration_id) {
            throw ValidationException::withMessages(['migration' => 'The migration to roll back is no longer the one applied last.']);
        }

        $migration = ProjectMigration::query()->lockForUpdate()->find($locked->migration_id);

        if ($migration === null || trim((string) $migration->down_sql) === '') {
            throw ValidationException::withMessages(['down_sql' => 'The migration applied last has no down script; it cannot be rolled back.']);
        }

        return [$locked->sequence, $locked->sequence];
    }

    /**
     * The range of a retried apply: it starts at the migration that locked the
     * pair, which must be the first one pending, and ends at $through.
     *
     * @return array{0: int, 1: int}
     *
     * @throws ValidationException
     */
    private function retryRange(MigrationTarget $target, MigrationStep $locked, int $through): array
    {
        // A $through before the locking migration leaves nothing pending in the range and is refused.
        $range = $this->pendingRange($target, $through);

        if ($range->first()->id !== $locked->migration_id) {
            throw ValidationException::withMessages(['migration' => 'The migration that locked this target is no longer the first one pending (it may have been withdrawn); it cannot be retried.']);
        }

        return [$range->first()->sequence, $range->last()->sequence];
    }

    /** The statement a retry of the step starts at: 1, unless earlier statements of a statement-by-statement migration took effect. */
    private function resumePoint(MigrationStep $locked): int
    {
        return MigrationResume::resumablePrefix($locked) + 1;
    }

    /** @throws AuthorizationException */
    private function authorizeRequest(MigrationTarget $target, User $requester): void
    {
        Gate::forUser($requester)->authorize('request', [MigrationRun::class, $target]);
    }

    /**
     * Write the run and claim the target for it. The range is a placeholder
     * until the caller has read the ledger under the claim.
     *
     * @throws ValidationException when the target is not ready or already holds a run
     */
    private function open(MigrationTarget $target, MigrationRunKind $kind, User $requester, ?string $note, ?MigrationRun $retryOf = null): MigrationRun
    {
        $run = new MigrationRun([
            'project_id' => $target->project_id,
            'connection_id' => $target->connection_id,
            'kind' => $kind,
            'from_sequence' => 0,
            'to_sequence' => 0,
            'retry_of_run_id' => $retryOf?->id,
            'requested_by' => $requester->id,
            'note' => $note,
        ]);
        $run->save();

        if (! $this->machine->claimTarget($target, $run)) {
            throw ValidationException::withMessages(['target' => 'This target cannot take a new run: another run is open on it, it is running or it is locked.']);
        }

        return $run;
    }

    /** @param  array<string, mixed>  $extra  further audit metadata of the request */
    private function fix(MigrationRun $run, MigrationTarget $target, User $requester, int $from, int $to, ?string $note, array $extra = []): MigrationRun
    {
        $run->forceFill(['from_sequence' => $from, 'to_sequence' => $to])->save();

        $project = $target->project;

        audit()->record(AuditEvent::MigrationRunRequested, team: $project->team, actor: $requester, connection: $target->connection, metadata: [
            'run_id' => $run->id,
            'project_id' => $project->id,
            'project' => $project->name,
            'kind' => $run->kind->value,
            'from_sequence' => $from,
            'to_sequence' => $to,
            ...($note !== null ? ['note' => $note] : []),
            ...$extra,
        ]);

        return $run->refresh();
    }

    /** @throws ValidationException */
    private function cleanNote(?string $note): ?string
    {
        $note = $note === null || trim($note) === '' ? null : trim($note);

        if ($note !== null && mb_strlen($note) > self::MAX_NOTE_LENGTH) {
            throw ValidationException::withMessages(['note' => 'The note may not be longer than '.self::MAX_NOTE_LENGTH.' characters.']);
        }

        return $note;
    }
}
