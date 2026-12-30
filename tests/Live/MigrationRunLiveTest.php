<?php

/*
 * Migration runs on a real application database (ADR-031, Faz 06).
 *
 * The Feature suite runs on SQLite, whose grammar silently drops the locking
 * clause, so a locked query PostgreSQL refuses (FOR UPDATE with an aggregate)
 * passes there and fails in production. This file opens, approves, rejects and
 * rolls back runs against the real server with the application's full schema.
 *
 * Runs only when QUERYPROXY_LIVE_APPDB_HOST is set (group "live-appdb"); see
 * AuditChainLiveTest.php for the environment. The database name must end in
 * "_test": the whole schema is built here and wiped afterwards, on the live
 * connection only.
 */

use App\Enums\MigrationRunKind;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationTargetState;
use App\Enums\ProjectMigrationStatus;
use App\Models\AuditLog;
use App\Models\MigrationRun;
use App\Models\MigrationStep;
use App\Services\Approvals\MigrationRunApprovalService;
use App\Services\Audit\AuditTriggers;
use App\Services\Migrations\MigrationAuthoringService;
use App\Services\Migrations\MigrationRunService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\Live\LiveAppDb;
use Tests\Support\MigrationLocks;
use Tests\Support\MigrationRunWorld;

pest()->group('live-appdb');

beforeEach(function () {
    if (! LiveAppDb::configured()) {
        LiveAppDb::failIfRequired();
        $this->markTestSkipped('Set '.LiveAppDb::ENV_PREFIX.'HOST (and _DRIVER, _PORT, _DATABASE, _USERNAME, _PASSWORD) to run the live migration run tests.');
    }

    $this->originalDefault = DB::getDefaultConnection();

    // start() refuses a database that does not look like a test one, and points the default connection at it.
    LiveAppDb::start();

    if (Schema::hasTable('audit_logs')) {
        (new AuditTriggers)->drop();
    }

    Artisan::call('db:wipe', ['--database' => LiveAppDb::CONNECTION, '--force' => true]);
    Artisan::call('migrate', ['--database' => LiveAppDb::CONNECTION, '--force' => true]);

    Notification::fake();
});

afterEach(function () {
    if (LiveAppDb::configured() && isset($this->originalDefault)) {
        try {
            // Wipe only when start() got as far as pointing the default connection at the live database.
            if (DB::getDefaultConnection() !== LiveAppDb::CONNECTION) {
                return;
            }

            if (Schema::hasTable('audit_logs')) {
                (new AuditTriggers)->drop();
            }

            Artisan::call('db:wipe', ['--database' => LiveAppDb::CONNECTION, '--force' => true]);
        } finally {
            LiveAppDb::stop($this->originalDefault);
        }
    }
});

test('an apply run opens, is approved and queues its steps on the real database', function () {
    $world = MigrationRunWorld::make(3);
    $service = app(MigrationRunService::class);

    $run = $service->requestApply($world->target, $world->writer, 2, 'live');

    expect($run->from_sequence)->toBe(1)
        ->and($run->to_sequence)->toBe(2)
        ->and($world->target->fresh()->active_run_id)->toBe($run->id);

    // A second open run on the pair is refused by the claim, not by a SQL error.
    expect(fn () => $service->requestApply($world->target, $world->dba))->toThrow(ValidationException::class);

    app(MigrationRunApprovalService::class)->approve($run, $world->dba);

    $steps = MigrationStep::where('run_id', $run->id)->orderBy('sequence')->pluck('sequence')->all();

    expect($steps)->toBe([1, 2])
        ->and($run->fresh()->status)->toBe(MigrationRunStatus::Queued)
        ->and($world->dispatcher->dispatched)->toHaveCount(1)
        ->and(AuditLog::where('action', 'migration_run.requested')->count())->toBe(1)
        ->and(AuditLog::where('action', 'migration_run.approved')->count())->toBe(1);
});

test('a rejection releases the pair and the rollback request reads the ledger on the real database', function () {
    $world = MigrationRunWorld::make(2);
    $service = app(MigrationRunService::class);

    $run = $service->requestApply($world->target, $world->writer);
    app(MigrationRunApprovalService::class)->reject($run, $world->dba, 'Not now');

    expect($run->fresh()->status)->toBe(MigrationRunStatus::Rejected)
        ->and($world->target->fresh()->active_run_id)->toBeNull();

    $applied = MigrationRun::factory()->create([
        'project_id' => $world->project->id,
        'connection_id' => $world->connection->id,
        'status' => MigrationRunStatus::Succeeded,
        'from_sequence' => 1,
        'to_sequence' => 2,
        'requested_by' => $world->dba->id,
    ]);

    foreach ([1, 2] as $sequence) {
        MigrationStep::factory()->applied()->create(['run_id' => $applied->id, 'migration_id' => $world->migrations[$sequence]->id, 'sequence' => $sequence]);
    }

    $rollback = $service->requestRollback($world->target, $world->dba);

    app(MigrationRunApprovalService::class)->approve($rollback, $world->otherDba);

    expect($rollback->fresh()->kind)->toBe(MigrationRunKind::Rollback)
        ->and(MigrationStep::where('run_id', $rollback->id)->sole()->sequence)->toBe(2);
});

test('a withdrawal unlocks on the real database and locks the targets before it touches the migration', function () {
    $world = MigrationRunWorld::make(2);
    MigrationLocks::lock($world, MigrationStepStatus::NotApplied);

    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = ['sql' => strtolower($query->sql), 'transaction' => DB::transactionLevel()];
    });

    app(MigrationAuthoringService::class)->withdraw($world->migrations[1], $world->dba);

    expect($world->target->fresh()->state)->toBe(MigrationTargetState::Ready)
        ->and($world->migrations[1]->fresh()->status)->toBe(ProjectMigrationStatus::Withdrawn);

    // The order a run request takes the same rows in. The other way round, a retry and a withdrawal deadlock.
    $first = fn (Closure $matches) => collect($queries)->search(fn (array $query) => $matches($query['sql']));
    $targetLock = $first(fn (string $sql) => str_contains($sql, 'migration_targets') && (str_contains($sql, 'for update') || str_contains($sql, 'updlock')));
    $migrationWrite = $first(fn (string $sql) => str_starts_with($sql, 'update') && str_contains($sql, 'project_migrations'));

    expect($targetLock)->toBeInt()
        ->and($migrationWrite)->toBeInt()
        ->and($targetLock)->toBeLessThan($migrationWrite)
        ->and($queries[$targetLock]['transaction'])->toBeGreaterThan(0);
});
