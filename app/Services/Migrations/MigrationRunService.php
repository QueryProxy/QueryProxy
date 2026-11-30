<?php

namespace App\Services\Migrations;

use App\Enums\AuditEvent;
use App\Enums\MigrationRunKind;
use App\Models\MigrationRun;
use App\Models\MigrationTarget;
use App\Models\ProjectMigration;
use App\Models\User;
use App\Services\Approvals\ApprovalNotifier;
use Illuminate\Auth\Access\AuthorizationException;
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

            return $this->fix($run, $target, $requester, $from, $to, $note);
        });

        ApprovalNotifier::runSubmitted($run);

        return $run;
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
    private function open(MigrationTarget $target, MigrationRunKind $kind, User $requester, ?string $note): MigrationRun
    {
        $run = new MigrationRun([
            'project_id' => $target->project_id,
            'connection_id' => $target->connection_id,
            'kind' => $kind,
            'from_sequence' => 0,
            'to_sequence' => 0,
            'requested_by' => $requester->id,
            'note' => $note,
        ]);
        $run->save();

        if (! $this->machine->claimTarget($target, $run)) {
            throw ValidationException::withMessages(['target' => 'This target cannot take a new run: another run is open on it, it is running or it is locked.']);
        }

        return $run;
    }

    private function fix(MigrationRun $run, MigrationTarget $target, User $requester, int $from, int $to, ?string $note): MigrationRun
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
