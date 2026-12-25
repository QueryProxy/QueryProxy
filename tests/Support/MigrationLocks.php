<?php

namespace Tests\Support;

use App\Enums\MigrationLockReason;
use App\Enums\MigrationRunKind;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStatementStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationTargetState;
use App\Enums\MigrationTxMode;
use App\Models\MigrationRun;
use App\Models\MigrationStatementExecution;
use App\Models\MigrationStep;

/**
 * A target that a run has left locked, the way the executor or the reaper leave
 * it: a failed run, its step in the given outcome, the statements it recorded,
 * and the pair locked on that step.
 */
final class MigrationLocks
{
    /**
     * @param  array<int, MigrationStatementStatus>  $statements  recorded statements by ordinal
     * @return array{0: MigrationRun, 1: MigrationStep}
     */
    public static function lock(
        MigrationRunWorld $world,
        MigrationStepStatus $outcome = MigrationStepStatus::Partial,
        MigrationRunKind $kind = MigrationRunKind::Apply,
        int $sequence = 1,
        int $toSequence = 3,
        array $statements = [],
        MigrationTxMode $txMode = MigrationTxMode::PerStatement,
        MigrationLockReason $reason = MigrationLockReason::Failed,
    ): array {
        $run = MigrationRun::factory()->create([
            'project_id' => $world->project->id,
            'connection_id' => $world->connection->id,
            'kind' => $kind,
            'status' => MigrationRunStatus::Failed,
            'from_sequence' => $sequence,
            'to_sequence' => $kind === MigrationRunKind::Rollback ? $sequence : $toSequence,
            'requested_by' => $world->writer->id,
            'reviewed_by' => $world->dba->id,
            'started_at' => now()->subMinutes(5),
            'finished_at' => now()->subMinute(),
        ]);

        $step = MigrationStep::factory()->create([
            'run_id' => $run->id,
            'migration_id' => $world->migrations[$sequence]->id,
            'sequence' => $sequence,
            'tx_mode' => $kind === MigrationRunKind::Rollback ? null : $txMode,
            'status' => $outcome,
            'started_at' => now()->subMinutes(5),
            'finished_at' => now()->subMinute(),
        ]);

        foreach ($statements as $ordinal => $status) {
            $statement = new MigrationStatementExecution;
            $statement->forceFill([
                'step_id' => $step->id,
                'ordinal' => $ordinal,
                'status' => $status,
                'affected_rows' => $status === MigrationStatementStatus::Succeeded ? 0 : null,
                'duration_ms' => $status === MigrationStatementStatus::Succeeded ? 12 : null,
                'started_at' => now()->subMinutes(4),
                'finished_at' => now()->subMinutes(3),
            ])->save();
        }

        $world->target->forceFill([
            'state' => MigrationTargetState::Locked,
            'active_run_id' => null,
            'locked_reason' => $reason,
            'locked_step_id' => $step->id,
            'locked_at' => now()->subMinute(),
        ])->save();

        return [$run->refresh(), $step->refresh()];
    }

    /** Migrations 1..$through are in the ledger through an applied step of an earlier, successful run. */
    public static function applyThrough(MigrationRunWorld $world, int $through): MigrationRun
    {
        $run = MigrationRun::factory()->create([
            'project_id' => $world->project->id,
            'connection_id' => $world->connection->id,
            'status' => MigrationRunStatus::Succeeded,
            'from_sequence' => 1,
            'to_sequence' => $through,
            'requested_by' => $world->dba->id,
        ]);

        for ($sequence = 1; $sequence <= $through; $sequence++) {
            MigrationStep::factory()->applied()->create([
                'run_id' => $run->id,
                'migration_id' => $world->migrations[$sequence]->id,
                'sequence' => $sequence,
            ]);
        }

        return $run;
    }
}
