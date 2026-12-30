<?php

namespace App\Services\Migrations;

use App\Enums\MigrationRunKind;
use App\Enums\MigrationStepStatus;
use App\Models\MigrationStep;
use App\Models\MigrationTarget;
use App\Models\ProjectMigration;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The ledger of one (project, connection) pair (ADR-031): which migrations
 * were applied to the target and which are still pending. It is read from the
 * application database only; nothing is read from, or written to, the target.
 *
 * A migration is in the ledger through a step that is applied or
 * resolved_applied, belongs to an apply or baseline run of that pair, and was
 * not rolled back. A rolled-back migration counts as pending again; applying
 * it again puts a new step in the ledger.
 */
class MigrationLedger
{
    /**
     * The ledger steps of the pair, in sequence order.
     *
     * @return Builder<MigrationStep>
     */
    public function stepsQuery(MigrationTarget $target): Builder
    {
        return MigrationStep::query()
            ->select('migration_steps.*')
            ->join('migration_runs', 'migration_runs.id', '=', 'migration_steps.run_id')
            ->where('migration_runs.project_id', $target->project_id)
            ->where('migration_runs.connection_id', $target->connection_id)
            ->whereIn('migration_runs.kind', array_map(
                fn (MigrationRunKind $kind) => $kind->value,
                array_filter(MigrationRunKind::cases(), fn (MigrationRunKind $kind) => $kind->writesLedger()),
            ))
            ->whereIn('migration_steps.status', array_map(
                fn (MigrationStepStatus $status) => $status->value,
                MigrationStepStatus::ledgerStatuses(),
            ))
            ->whereNull('migration_steps.rolled_back_at')
            ->orderBy('migration_steps.sequence');
    }

    /**
     * Applied steps, lowest sequence first.
     *
     * @return Collection<int, MigrationStep>
     */
    public function applied(MigrationTarget $target): Collection
    {
        return $this->stepsQuery($target)->get();
    }

    /** The step of the migration applied last, the only one a rollback may take back. */
    public function lastApplied(MigrationTarget $target): ?MigrationStep
    {
        return $this->stepsQuery($target)->reorder('migration_steps.sequence', 'desc')->first();
    }

    /** Whether nothing was applied yet; a baseline is possible only then. */
    public function isEmpty(MigrationTarget $target): bool
    {
        return ! $this->stepsQuery($target)->exists();
    }

    /**
     * Published migrations of the project that are not in the pair's ledger,
     * lowest sequence first. A run covers a contiguous range that starts at the
     * first of them. Drafts and withdrawn migrations are never pending.
     *
     * @param  int|null  $throughSequence  keep only migrations up to this number
     * @return Collection<int, ProjectMigration>
     */
    public function pending(MigrationTarget $target, ?int $throughSequence = null): Collection
    {
        return ProjectMigration::query()
            ->published()
            ->where('project_id', $target->project_id)
            ->whereNotIn('id', $this->stepsQuery($target)->reorder()->select('migration_steps.migration_id'))
            ->when($throughSequence !== null, fn (Builder $query) => $query->where('sequence', '<=', $throughSequence))
            ->orderBy('sequence')
            ->get();
    }

    public function firstPending(MigrationTarget $target): ?ProjectMigration
    {
        return $this->pending($target)->first();
    }
}
