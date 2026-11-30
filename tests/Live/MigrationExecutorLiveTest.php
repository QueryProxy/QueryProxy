<?php

/*
 * The executor's application-database writes on a real application database
 * (ADR-031, Faz 07): the migration slot's conditional UPDATE with its subquery,
 * the dispatch of a step inside a transaction, and the transaction that settles
 * a refused step (step, run, target, slot and the audit chain together).
 *
 * The Feature suite runs on SQLite, which says nothing about row locks or how
 * the other servers read these statements. Statements on a target are in
 * tests/Integration/Migrations.
 *
 * Runs only when QUERYPROXY_LIVE_APPDB_HOST is set (group "live-appdb"); see
 * AuditChainLiveTest.php for the environment. The database name must end in
 * "_test": the whole schema is built here and wiped afterwards.
 */

use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationTargetState;
use App\Models\AuditLog;
use App\Models\MigrationStep;
use App\Models\ProjectMigration;
use App\Services\Approvals\MigrationRunApprovalService;
use App\Services\Audit\AuditTriggers;
use App\Services\Connections\DynamicConnectionFactory;
use App\Services\Migrations\ConnectionMigrationSlot;
use App\Services\Migrations\Contracts\DispatchesMigrationSteps;
use App\Services\Migrations\MigrationChecksum;
use App\Services\Migrations\MigrationExecutor;
use App\Services\Migrations\MigrationRunService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Tests\Live\LiveAppDb;
use Tests\Support\MigrationRunWorld;

pest()->group('live-appdb');

beforeEach(function () {
    if (! LiveAppDb::configured()) {
        LiveAppDb::failIfRequired();
        $this->markTestSkipped('Set '.LiveAppDb::ENV_PREFIX.'HOST (and _DRIVER, _PORT, _DATABASE, _USERNAME, _PASSWORD) to run the live migration executor tests.');
    }

    $this->originalDefault = DB::getDefaultConnection();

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

test('the migration slot is taken, kept and handed on with conditional updates', function () {
    $slots = app(ConnectionMigrationSlot::class);
    $world = MigrationRunWorld::make(1);
    $connectionId = $world->connection->id;

    $holder = MigrationStep::factory()->status(MigrationStepStatus::Running)->create();
    $other = MigrationStep::factory()->create();

    expect($slots->acquire($connectionId, $holder->id, 600))->toBeTrue()
        ->and($slots->acquire($connectionId, $holder->id, 600))->toBeTrue()
        ->and($slots->acquire($connectionId, $other->id, 600))->toBeFalse();

    // A lapsed lease does not free the slot of a step that is still running ...
    DB::table('connection_migration_slots')->where('connection_id', $connectionId)->update(['lease_expires_at' => now()->subMinute()]);

    expect($slots->acquire($connectionId, $other->id, 600))->toBeFalse();

    // ... but does once that step is no longer running.
    $holder->forceFill(['status' => MigrationStepStatus::Unknown])->save();

    expect($slots->acquire($connectionId, $other->id, 600))->toBeTrue()
        ->and($slots->release($other->id))->toBeTrue()
        ->and($slots->holder($connectionId))->toBeNull();
});

test('the job row of a step dispatch rolls back with the transaction around it', function () {
    $world = MigrationRunWorld::make(1);
    $run = app(MigrationRunService::class)->requestApply($world->target, $world->writer);
    app(MigrationRunApprovalService::class)->approve($run, $world->dba);
    $step = $run->steps()->first();

    app()->forgetInstance(DispatchesMigrationSteps::class);

    try {
        DB::transaction(function () use ($step) {
            app(DispatchesMigrationSteps::class)->dispatchStep($step);

            throw new RuntimeException('undo');
        });
    } catch (RuntimeException) {
    }

    expect(DB::table('jobs')->count())->toBe(0);

    DB::transaction(fn () => app(DispatchesMigrationSteps::class)->dispatchStep($step));

    expect(DB::table('jobs')->where('queue', 'migrations')->count())->toBe(1);
});

test('a refused step settles its run, target, slot and audit records together', function () {
    $this->partialMock(DynamicConnectionFactory::class, fn ($mock) => $mock->shouldNotReceive('configure'));

    $world = MigrationRunWorld::make(1);
    $migration = $world->migrations[1];
    $migration->forceFill(['checksum' => MigrationChecksum::ofMigration($migration)])->save();

    $run = app(MigrationRunService::class)->requestApply($world->target, $world->writer);
    app(MigrationRunApprovalService::class)->approve($run, $world->dba);
    $step = $run->steps()->first();

    ProjectMigration::whereKey($migration->id)->update(['up_sql' => 'DROP TABLE users']);

    expect(app(MigrationExecutor::class)->execute($step, 'worker-a'))->toBeTrue();

    expect($step->fresh()->status)->toBe(MigrationStepStatus::NotApplied)
        ->and($run->fresh()->status)->toBe(MigrationRunStatus::Failed)
        ->and($world->target->fresh()->state)->toBe(MigrationTargetState::Locked)
        ->and(app(ConnectionMigrationSlot::class)->holder($world->connection->id))->toBeNull()
        ->and(AuditLog::where('action', 'migration_run.step_failed')->count())->toBe(1)
        ->and(AuditLog::where('action', 'migration_target.locked')->count())->toBe(1);
});
