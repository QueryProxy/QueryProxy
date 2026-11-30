<?php

/*
 * Migration runs on a real MySQL or MariaDB target (ADR-031, Faz 07): DDL is
 * not transactional there, so a migration runs statement by statement and a
 * failure half-way leaves the statements before it applied. The first of them
 * is on the target, the failed one is recorded as failed, the rest never start.
 *
 * Group "integration"; skipped without QUERYPROXY_IT_* or on another driver.
 */

use App\Enums\MigrationLockReason;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStatementStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationTargetState;
use App\Enums\MigrationTxMode;
use App\Services\Execution\TargetSession;
use App\Services\Migrations\MigrationExecutor;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Integration\IntegrationTarget;
use Tests\Integration\Migrations\MigrationItWorld;

beforeEach(function () {
    if (! IntegrationTarget::configured()) {
        IntegrationTarget::failIfRequired('the server is not configured.');
        $this->markTestSkipped(IntegrationTarget::SKIP_MESSAGE);
    }

    if (! IntegrationTarget::isMysqlFamily()) {
        $this->markTestSkipped('MySQL and MariaDB only.');
    }

    Notification::fake();

    $this->it = IntegrationTarget::start();
    $this->world = MigrationItWorld::make($this->it);
});

afterEach(function () {
    if (isset($this->it)) {
        $this->it->stop();
    }
});

test('a run of three migrations completes and the ledger shows all three applied', function () {
    $w = $this->world;

    foreach ([1, 2, 3] as $n) {
        $w->publish("CREATE TABLE {m{$n}} (id INT NOT NULL PRIMARY KEY); INSERT INTO {m{$n}} VALUES ({$n})");
    }

    $run = $w->approveApply();
    $run = $w->drain($run);

    expect($run->status)->toBe(MigrationRunStatus::Succeeded)
        ->and($w->ledger())->toBe([1, 2, 3])
        ->and($w->target->fresh()->state)->toBe(MigrationTargetState::Ready)
        ->and(DB::table('jobs')->where('queue', 'migrations')->count())->toBe(3);

    foreach ([1, 2, 3] as $n) {
        $step = $w->step($run, $n);

        expect($this->it->tableExists("m{$n}"))->toBeTrue()
            ->and($step->status)->toBe(MigrationStepStatus::Applied)
            ->and($step->tx_mode)->toBe(MigrationTxMode::PerStatement)
            ->and($step->pg_xid)->toBeNull()
            ->and($step->backend_pid)->toBeGreaterThan(0)
            ->and($step->statements->pluck('status.value')->unique()->all())->toBe(['succeeded']);
    }
});

test('a failing second statement leaves the first applied and the third never started', function () {
    $w = $this->world;

    $w->publish('CREATE TABLE {m1} (id INT NOT NULL PRIMARY KEY); INSERT INTO {m9} VALUES (1); CREATE TABLE {m3} (id INT)');
    $w->publish('CREATE TABLE {m4} (id INT)');

    $run = $w->apply();
    $step = $w->step($run, 1);

    expect($run->status)->toBe(MigrationRunStatus::Failed)
        ->and($step->status)->toBe(MigrationStepStatus::Partial)
        ->and($step->error_message)->not->toBeEmpty()
        ->and($this->it->tableExists('m1'))->toBeTrue()
        ->and($this->it->tableExists('m3'))->toBeFalse()
        ->and($step->statements->pluck('ordinal')->all())->toBe([1, 2])
        ->and($step->statements->pluck('status.value')->all())->toBe(['succeeded', 'failed'])
        ->and($step->statements->last()->error_message)->not->toBeEmpty()
        // The next migration never started, and nothing of this one is in the ledger.
        ->and($w->step($run, 2)->status)->toBe(MigrationStepStatus::Pending)
        ->and($this->it->tableExists('m4'))->toBeFalse()
        ->and($w->ledger())->toBe([]);

    $target = $w->target->fresh();

    expect($target->state)->toBe(MigrationTargetState::Locked)
        ->and($target->locked_reason)->toBe(MigrationLockReason::Failed)
        ->and($target->locked_step_id)->toBe($step->id);
});

test('a migration whose first statement fails is not applied', function () {
    $w = $this->world;

    $w->publish('INSERT INTO {m9} VALUES (1); CREATE TABLE {m2} (id INT)');

    $run = $w->apply();
    $step = $w->step($run, 1);

    expect($step->status)->toBe(MigrationStepStatus::NotApplied)
        ->and($step->statements->pluck('status.value')->all())->toBe(['failed'])
        ->and($this->it->tableExists('m2'))->toBeFalse()
        ->and($w->target->fresh()->state)->toBe(MigrationTargetState::Locked);
});

test('the same step delivered twice runs its statements once', function () {
    $w = $this->world;

    $w->publish('INSERT INTO {sink} VALUES (1)');
    $run = $w->approveApply();
    $step = $w->step($run, 1);

    $executor = app(MigrationExecutor::class);

    expect($executor->execute($step, 'worker-a'))->toBeTrue()
        ->and($executor->execute($step->fresh(), 'worker-b'))->toBeTrue()
        ->and($executor->execute($step, 'worker-b'))->toBeTrue();

    expect($this->it->sinkCount())->toBe(1)
        ->and($step->fresh()->worker_id)->toBe('worker-a')
        ->and($step->statements()->count())->toBe(1);
});

test('a refused migration never reaches the target', function () {
    $w = $this->world;

    $migration = $w->publish('CREATE TABLE {m1} (id INT)');
    $run = $w->approveApply();

    $migration->forceFill(['up_sql' => $w->sql('CREATE TABLE {m1} (id INT, extra INT)')])->save();

    $w->drain($run);

    expect($w->step($run, 1)->status)->toBe(MigrationStepStatus::NotApplied)
        ->and($this->it->tableExists('m1'))->toBeFalse()
        ->and($w->step($run, 1)->statements()->count())->toBe(0);
});

test('the migration session carries lock timeouts, including the metadata lock one', function () {
    $w = $this->world;

    // The session of the migration is gone afterwards, so the migration reports its own limits.
    $w->publish('INSERT INTO {sink} SELECT @@SESSION.lock_wait_timeout');
    config(['queryproxy.migrations.lock_timeout' => 7]);

    $run = $w->apply();

    expect($run->status)->toBe(MigrationRunStatus::Succeeded)
        ->and((int) $this->it->admin()->selectOne('SELECT n FROM '.$this->it->table('sink'))->n)->toBe(7)
        ->and($w->step($run, 1)->statements->first()->status)->toBe(MigrationStatementStatus::Succeeded);
});

test('a session whose sql_mode changes how quotes are read is refused', function () {
    $db = $this->it->session('mode');
    $driver = IntegrationTarget::driver();
    $session = app(TargetSession::class);

    $session->assertMigrationSessionSafe($db, $driver);

    $db->unprepared("SET SESSION sql_mode = 'ANSI_QUOTES'");

    expect(fn () => $session->assertMigrationSessionSafe($db, $driver))->toThrow(RuntimeException::class, 'ANSI_QUOTES');
});

test('the started record is committed before the statement reaches the target', function () {
    $w = $this->world;
    $seen = [];

    DB::listen(function (QueryExecuted $query) use (&$seen) {
        if (str_starts_with($query->connectionName, 'queryproxy_target_') && str_contains($query->sql, 'INSERT INTO')) {
            $seen[] = DB::table('migration_statement_executions')->pluck('status')->all();
        }
    });

    $w->publish('INSERT INTO {sink} VALUES (1)');
    $w->apply();

    expect($seen)->toBe([['started']]);
});
