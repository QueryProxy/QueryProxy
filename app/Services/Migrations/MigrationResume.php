<?php

namespace App\Services\Migrations;

use App\Enums\MigrationStatementStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationTxMode;
use App\Models\MigrationStatementExecution;
use App\Models\MigrationStep;
use Illuminate\Support\Facades\DB;

/**
 * Where a retry run picks a migration up again (ADR-031, K-4).
 *
 * A migration that runs statement by statement and was interrupted has a
 * prefix of statements recorded as succeeded: those are in place on the target
 * and are not run again. The retry run resumes at the first statement after
 * that prefix, which is the first one not recorded as succeeded (a statement
 * recorded as failed or unknown is therefore run again, because a DBA approved
 * the retry knowing it).
 *
 * The new step carries the prefix over as statement records of its own, with
 * the timestamps of the original executions, so everything that reads one
 * step's statements (the run page, the reaper's "every statement succeeded"
 * proof, the next retry) sees the whole migration. The records of the earlier
 * step stay as they were. The executor carries them over in the transaction
 * that claims the step: a retry of a retry reads only the step before it, so
 * no claimed step may lack them.
 *
 * A migration that ran in one PostgreSQL transaction has no such prefix: its
 * statements are rolled back, so a retry always starts at statement 1.
 */
final class MigrationResume
{
    /** The step of the retried run that was this migration's last attempt, or null for a step that is not a retry. */
    public static function previousStep(MigrationStep $step): ?MigrationStep
    {
        $retriedRunId = $step->run->retry_of_run_id;

        if ($retriedRunId === null) {
            return null;
        }

        return MigrationStep::query()
            ->where('run_id', $retriedRunId)
            ->where('migration_id', $step->migration_id)
            ->whereIn('status', [MigrationStepStatus::NotApplied->value, MigrationStepStatus::Partial->value, MigrationStepStatus::Unknown->value])
            ->first();
    }

    /**
     * Carry over into the step what the attempt it retries put on the target.
     *
     * @return array{carried: int, inDoubt: bool} statements carried over, and whether the retried attempt ended `unknown`
     */
    public static function resume(MigrationStep $step): array
    {
        $previous = self::previousStep($step);

        if ($previous === null) {
            return ['carried' => 0, 'inDoubt' => false];
        }

        $prefix = self::resumablePrefix($previous);
        self::carryOver($previous, $step, $prefix);

        return ['carried' => $prefix, 'inDoubt' => $previous->status === MigrationStepStatus::Unknown];
    }

    /** How many statements of the step's attempt a retry does not run again: none when it was one transaction. */
    public static function resumablePrefix(MigrationStep $attempt): int
    {
        // A transaction that ended in doubt may still hold "succeeded" records; it was rolled back or committed as a whole.
        if ($attempt->pg_xid !== null || $attempt->tx_mode === MigrationTxMode::Transactional) {
            return 0;
        }

        return self::succeededPrefix($attempt);
    }

    /** How many statements, counted from the first without a gap, the step has recorded as succeeded. */
    public static function succeededPrefix(MigrationStep $step): int
    {
        $prefix = 0;

        foreach (MigrationStatementExecution::query()->where('step_id', $step->id)->orderBy('ordinal')->get() as $statement) {
            if ($statement->ordinal !== $prefix + 1 || $statement->status !== MigrationStatementStatus::Succeeded) {
                break;
            }

            $prefix++;
        }

        return $prefix;
    }

    /**
     * Copy the first $count succeeded statements of $from into $to, all of them
     * or none: a shorter copy would read as a shorter prefix and a later retry
     * would run a statement again. Does nothing when $to already has statement
     * records (a second delivery, or a step that was resumed before), so it can
     * be repeated.
     */
    public static function carryOver(MigrationStep $from, MigrationStep $to, int $count): void
    {
        if ($count < 1) {
            return;
        }

        DB::transaction(function () use ($from, $to, $count): void {
            if (MigrationStatementExecution::query()->where('step_id', $to->id)->get()->isNotEmpty()) {
                return;
            }

            $statements = MigrationStatementExecution::query()
                ->where('step_id', $from->id)
                ->where('ordinal', '<=', $count)
                ->where('status', MigrationStatementStatus::Succeeded->value)
                ->orderBy('ordinal')
                ->get();

            foreach ($statements as $statement) {
                $copy = new MigrationStatementExecution;
                $copy->forceFill([
                    'step_id' => $to->id,
                    'ordinal' => $statement->ordinal,
                    'status' => MigrationStatementStatus::Succeeded,
                    'affected_rows' => $statement->affected_rows,
                    'duration_ms' => $statement->duration_ms,
                    'started_at' => $statement->started_at,
                    'finished_at' => $statement->finished_at,
                ])->save();
            }
        });
    }
}
