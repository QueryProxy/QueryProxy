<?php

namespace App\Services\Approvals;

use App\Enums\AuditEvent;
use App\Enums\MigrationRunKind;
use App\Enums\MigrationRunStatus;
use App\Models\MigrationRun;
use App\Models\MigrationStep;
use App\Models\ProjectMigration;
use App\Models\User;
use App\Services\Migrations\Contracts\DispatchesMigrationSteps;
use App\Services\Migrations\MigrationLedger;
use App\Services\Migrations\MigrationStateMachine;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Decisions on migration runs (ADR-010, ADR-031), for every channel. The
 * rules (no self-review, override with a mandatory reason, a decision lands
 * only once) are the ones of ApprovalService, shared through DecisionRules.
 *
 * Each decision is one transaction that starts with a conditional UPDATE of
 * the run, so two concurrent decisions cannot both win: the loser gets
 * "already decided" and changes nothing. An approval writes the step rows,
 * queues the run and dispatches its first step in that same transaction; if
 * any of it fails the run is still pending. A rejection or cancellation
 * releases the target the run claimed when it was opened.
 */
class MigrationRunApprovalService
{
    public function __construct(
        private readonly MigrationStateMachine $machine,
        private readonly MigrationLedger $ledger,
        // Resolved with the service, before any state changes: without a dispatcher an approval would strand the run.
        private readonly DispatchesMigrationSteps $dispatcher,
    ) {}

    public function isOverride(MigrationRun $run, User $reviewer): bool
    {
        return DecisionRules::isOverride($run->project->team, $run->requested_by, $reviewer);
    }

    /**
     * @param  string|null  $reason  Mandatory (non-empty) for an override, on every channel.
     *
     * @throws AuthorizationException when the reviewer may not decide, or the run was already decided
     * @throws ValidationException when an override comes without a reason, or the run's range no longer holds
     */
    public function approve(MigrationRun $run, User $reviewer, string $channel = 'web', ?string $reason = null): void
    {
        Gate::forUser($reviewer)->authorize('review', $run);

        $isOverride = $this->isOverride($run, $reviewer);
        $reason = DecisionRules::approvalReason($isOverride, $reason);

        $this->decide($run, function () use ($run, $reviewer, $channel, $reason, $isOverride) {
            $claimed = $this->machine->transitionRun($run, MigrationRunStatus::Pending, MigrationRunStatus::Approved, [
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now(),
                'review_channel' => $channel,
            ]);

            if (! $claimed) {
                throw DecisionRules::alreadyDecided('run');
            }

            $steps = $this->createSteps($run);

            $this->machine->transitionRun($run, MigrationRunStatus::Approved, MigrationRunStatus::Queued);

            audit()->record(AuditEvent::MigrationRunApproved, team: $run->project->team, actor: $reviewer, connection: $run->connection, metadata: [
                'run_id' => $run->id,
                'project_id' => $run->project_id,
                'kind' => $run->kind->value,
                'channel' => $channel,
                'steps' => $steps->count(),
                'override' => $isOverride,
                ...($isOverride ? ['reason' => $reason] : []),
            ]);

            $this->dispatcher->dispatchStep($steps->first());
        });

        ApprovalNotifier::runDecided($run);
    }

    /**
     * @throws AuthorizationException
     * @throws ValidationException when the reason is longer than allowed
     */
    public function reject(MigrationRun $run, User $reviewer, string $reason, string $channel = 'web'): void
    {
        Gate::forUser($reviewer)->authorize('review', $run);

        $reason = DecisionRules::rejectionReason($reason);

        $this->decide($run, function () use ($run, $reviewer, $reason, $channel) {
            $claimed = $this->machine->transitionRun($run, MigrationRunStatus::Pending, MigrationRunStatus::Rejected, [
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now(),
                'review_channel' => $channel,
                'rejection_reason' => $reason,
            ]);

            if (! $claimed) {
                throw DecisionRules::alreadyDecided('run');
            }

            $this->releaseTarget($run);

            audit()->record(AuditEvent::MigrationRunRejected, team: $run->project->team, actor: $reviewer, connection: $run->connection, metadata: [
                'run_id' => $run->id,
                'project_id' => $run->project_id,
                'channel' => $channel,
                'reason' => $reason,
            ]);
        });

        ApprovalNotifier::runDecided($run);
    }

    /** @throws AuthorizationException */
    public function cancel(MigrationRun $run, User $user, string $channel = 'web'): void
    {
        Gate::forUser($user)->authorize('cancel', $run);

        $this->decide($run, function () use ($run, $user, $channel) {
            if (! $this->machine->transitionRun($run, MigrationRunStatus::Pending, MigrationRunStatus::Cancelled)) {
                throw DecisionRules::alreadyDecided('run');
            }

            $this->releaseTarget($run);

            audit()->record(AuditEvent::MigrationRunCancelled, team: $run->project->team, actor: $user, connection: $run->connection, metadata: [
                'run_id' => $run->id,
                'project_id' => $run->project_id,
                'channel' => $channel,
            ]);
        });

        ApprovalNotifier::runCancelled($run);
    }

    /**
     * Run a decision in one transaction. When it fails the database is back
     * where it was, but the caller's model was refreshed by the claim: reload
     * it, so the caller sees the status the run really has and a retry meets
     * the real reason instead of a stale "not pending".
     *
     * @param  callable(): void  $decision
     */
    private function decide(MigrationRun $run, callable $decision): void
    {
        try {
            DB::transaction($decision);
        } catch (Throwable $e) {
            $run->refresh();

            throw $e;
        }
    }

    /**
     * Let go of the target the run claimed when it was opened. The claim is
     * held by the run, so there is nothing to do when it is no longer ours.
     */
    private function releaseTarget(MigrationRun $run): void
    {
        $target = $run->target();

        if ($target !== null) {
            $this->machine->releaseTarget($target, $run);
        }
    }

    /**
     * One step per migration of the run's range, in sequence order. The
     * migrations are read locked and checked against what was requested: the
     * target has been held by the run since it was opened, so the ledger has
     * not moved, but a migration that is no longer published (or a rollback
     * whose migration lost its down script) must not reach the queue.
     *
     * @return Collection<int, MigrationStep>
     *
     * @throws ValidationException
     */
    private function createSteps(MigrationRun $run): Collection
    {
        $target = $run->target();

        $migrations = ProjectMigration::query()
            ->lockForUpdate()
            ->published()
            ->where('project_id', $run->project_id)
            ->whereBetween('sequence', [$run->from_sequence, $run->to_sequence])
            ->orderBy('sequence')
            ->get();

        if ($target === null) {
            throw ValidationException::withMessages(['target' => 'The target of this run no longer exists.']);
        }

        if ($run->kind === MigrationRunKind::Rollback) {
            $last = $this->ledger->lastApplied($target);
            $migration = $migrations->first();

            if ($migrations->count() !== 1 || $last?->migration_id !== $migration->id || trim((string) $migration->down_sql) === '') {
                throw ValidationException::withMessages(['migration' => 'The migration to roll back is no longer the one applied last, or has no down script.']);
            }
        } else {
            $expected = $this->ledger->pending($target, $run->to_sequence)->pluck('id')->all();

            // Both ends of the range were published when the run was opened; a withdrawn end shows here.
            $endsHold = $migrations->isNotEmpty()
                && $migrations->first()->sequence === $run->from_sequence
                && $migrations->last()->sequence === $run->to_sequence;

            if (! $endsHold || $migrations->pluck('id')->all() !== $expected) {
                throw ValidationException::withMessages(['migration' => 'The migrations of this run changed since it was requested; request it again.']);
            }
        }

        return $migrations->map(function (ProjectMigration $migration) use ($run) {
            $step = new MigrationStep([
                'run_id' => $run->id,
                'migration_id' => $migration->id,
                'sequence' => $migration->sequence,
                'checksum' => $migration->checksum,
                // A rollback runs the down script, whose mode the executor works out itself.
                'tx_mode' => $run->kind === MigrationRunKind::Rollback ? null : $migration->tx_mode,
                'timeout_seconds' => $migration->timeout_seconds,
            ]);
            $step->save();

            return $step;
        })->values();
    }
}
