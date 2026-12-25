<?php

namespace App\Services\Migrations;

use App\Enums\MigrationRunKind;
use App\Models\Connection;
use App\Models\MigrationRun;
use App\Models\MigrationStep;
use App\Models\MigrationTarget;
use App\Models\ProjectMigration;

/**
 * What one execution of a claimed step works with, gathered once so the
 * executor's methods do not pass a dozen arguments around.
 */
final class MigrationStepContext
{
    /** Statements whose "started" record was committed: any of them may have reached the target. */
    public int $recordedStatements = 0;

    /** Whether this attempt has sent a statement of the migration to the target. */
    public bool $sent = false;

    public function __construct(
        public readonly MigrationStep $step,
        public readonly MigrationRun $run,
        public readonly MigrationTarget $target,
        public readonly Connection $connection,
        public readonly ProjectMigration $migration,
        public readonly string $workerId,
        public readonly int $timeout,
        public readonly int $leaseSeconds,
        public readonly int $startedAt,
        /** Statements an earlier attempt of a retried migration already put on the target. */
        public readonly int $carried = 0,
        /** The retried attempt ended without anyone being able to say what it left. */
        public readonly bool $earlierInDoubt = false,
    ) {}

    public function isRollback(): bool
    {
        return $this->run->kind === MigrationRunKind::Rollback;
    }

    public function elapsedMs(): int
    {
        return intdiv(hrtime(true) - $this->startedAt, 1_000_000);
    }
}
