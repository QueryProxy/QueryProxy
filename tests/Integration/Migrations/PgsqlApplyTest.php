<?php

/*
 * Migration runs on a real PostgreSQL target (ADR-031, Faz 07): a transactional
 * migration is one transaction (its xid stored first), a statement that cannot
 * run in a transaction block runs alone, and a failure leaves nothing behind.
 * The application database is a throwaway SQLite file (IntegrationTarget); the
 * executor runs in this process, one step after the other.
 *
 * Group "integration"; skipped without QUERYPROXY_IT_* or on another driver.
 */

use App\Enums\DbDriver;
use App\Enums\MigrationLockReason;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStatementStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationTargetState;
use App\Enums\MigrationTxMode;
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

    if (IntegrationTarget::driver() !== DbDriver::Pgsql || IntegrationTarget::flavor() !== '') {
        $this->markTestSkipped('PostgreSQL only.');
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

    // The first step went to the queue with the approval.
    expect(DB::table('jobs')->where('queue', 'migrations')->count())->toBe(1);

    $run = $w->drain($run);

    expect($run->status)->toBe(MigrationRunStatus::Succeeded)
        ->and($run->started_at)->not->toBeNull()
        ->and($run->finished_at)->not->toBeNull()
        ->and($w->ledger())->toBe([1, 2, 3])
        ->and($w->pending())->toBe([])
        ->and($w->target->fresh()->state)->toBe(MigrationTargetState::Ready)
        ->and($w->target->fresh()->active_run_id)->toBeNull()
        // Each applied step queued the next one in the same transaction that recorded it.
        ->and(DB::table('jobs')->where('queue', 'migrations')->count())->toBe(3);

    foreach ([1, 2, 3] as $n) {
        $step = $w->step($run, $n);

        expect($this->it->tableExists("m{$n}"))->toBeTrue()
            ->and($step->status)->toBe(MigrationStepStatus::Applied)
            ->and($step->tx_mode)->toBe(MigrationTxMode::Transactional)
            ->and($step->pg_xid)->toMatch('/^\d+$/')
            ->and($step->backend_pid)->toBeGreaterThan(0)
            ->and($step->statements->pluck('status.value')->unique()->all())->toBe(['succeeded'])
            ->and($step->statements)->toHaveCount(2)
            ->and($step->statements->first()->duration_ms)->not->toBeNull();
    }

    expect($this->it->admin()->selectOne('SELECT COUNT(*) AS n FROM '.$this->it->table('m2'))->n)->toBe(1);
});

test('a failing second statement leaves nothing on the target and locks it', function () {
    $w = $this->world;

    $w->publish('CREATE TABLE {m1} (id INT NOT NULL PRIMARY KEY)');
    $w->publish('CREATE TABLE {m2} (id INT NOT NULL PRIMARY KEY); INSERT INTO {m9} VALUES (1); CREATE TABLE {m3} (id INT)');
    $w->publish('CREATE TABLE {m4} (id INT)');

    $run = $w->apply();
    $second = $w->step($run, 2);

    expect($run->status)->toBe(MigrationRunStatus::Failed)
        ->and($w->step($run, 1)->status)->toBe(MigrationStepStatus::Applied)
        ->and($second->status)->toBe(MigrationStepStatus::NotApplied)
        ->and($second->error_message)->not->toBeEmpty()
        // The whole migration was rolled back: no table, not even the one of statement 1.
        ->and($this->it->tableExists('m2'))->toBeFalse()
        ->and($this->it->tableExists('m3'))->toBeFalse()
        ->and($second->statements->pluck('status.value')->all())->toBe(['rolled_back', 'failed'])
        // The third migration never started.
        ->and($w->step($run, 3)->status)->toBe(MigrationStepStatus::Pending)
        ->and($this->it->tableExists('m4'))->toBeFalse()
        ->and($w->ledger())->toBe([1]);

    $target = $w->target->fresh();

    expect($target->state)->toBe(MigrationTargetState::Locked)
        ->and($target->locked_reason)->toBe(MigrationLockReason::Failed)
        ->and($target->locked_step_id)->toBe($second->id)
        ->and($target->active_run_id)->toBeNull();
});

test('the same step delivered twice runs its statements once', function () {
    $w = $this->world;

    $w->publish('INSERT INTO {sink} VALUES (1)');
    $run = $w->approveApply();
    $step = $w->step($run, 1);

    $executor = app(MigrationExecutor::class);

    expect($executor->execute($step, 'worker-a'))->toBeTrue()
        ->and($executor->execute($step->fresh(), 'worker-b'))->toBeTrue()
        // A stale copy of the job still holds the old, pending model.
        ->and($executor->execute($step, 'worker-b'))->toBeTrue();

    expect($this->it->sinkCount())->toBe(1)
        ->and($step->fresh()->worker_id)->toBe('worker-a')
        ->and($step->statements()->count())->toBe(1)
        ->and($run->fresh()->status)->toBe(MigrationRunStatus::Succeeded);
});

test('a statement that cannot run in a transaction block runs alone and outside one', function () {
    $w = $this->world;

    $w->publish('CREATE INDEX CONCURRENTLY {m1}_label ON {items} (label)');
    $run = $w->apply();
    $step = $w->step($run, 1);

    expect($run->status)->toBe(MigrationRunStatus::Succeeded)
        ->and($step->tx_mode)->toBe(MigrationTxMode::NonTransactional)
        ->and($step->pg_xid)->toBeNull()
        ->and((int) $this->it->admin()->selectOne('SELECT COUNT(*) AS n FROM pg_indexes WHERE indexname = ?', [$this->it->table('m1').'_label'])->n)->toBe(1);
});

test('a failing statement outside a transaction is not applied and locks the target', function () {
    $w = $this->world;

    $w->publish('CREATE INDEX CONCURRENTLY {m1}_nope ON {items} (no_such_column)');
    $run = $w->apply();
    $step = $w->step($run, 1);

    expect($run->status)->toBe(MigrationRunStatus::Failed)
        ->and($step->status)->toBe(MigrationStepStatus::NotApplied)
        ->and($step->statements->pluck('status.value')->all())->toBe(['failed'])
        // A late failure of CONCURRENTLY can leave an INVALID index: the dba is told.
        ->and($step->error_message)->toContain('INVALID index')
        ->and($w->target->fresh()->state)->toBe(MigrationTargetState::Locked);
});

test('a refused migration never reaches the target', function () {
    $w = $this->world;

    $migration = $w->publish('CREATE TABLE {m1} (id INT)');
    $run = $w->approveApply();

    // Changed after publish and approval.
    $migration->forceFill(['up_sql' => $w->sql('CREATE TABLE {m1} (id INT, extra INT)')])->save();

    $w->drain($run);

    expect($w->step($run, 1)->status)->toBe(MigrationStepStatus::NotApplied)
        ->and($this->it->tableExists('m1'))->toBeFalse()
        ->and($w->step($run, 1)->statements()->count())->toBe(0)
        ->and($w->target->fresh()->state)->toBe(MigrationTargetState::Locked);
});

test('every statement of a migration is recorded as started before it runs', function () {
    $w = $this->world;

    $w->publish('INSERT INTO {sink} VALUES (1)');
    $w->publish('INSERT INTO {sink} VALUES (2)');
    $run = $w->apply();

    // The unique (step, ordinal) key is the intent record; each step has exactly its own.
    foreach ([1, 2] as $n) {
        $statements = $w->step($run, $n)->statements;

        expect($statements)->toHaveCount(1)
            ->and($statements->first()->ordinal)->toBe(1)
            ->and($statements->first()->status)->toBe(MigrationStatementStatus::Succeeded)
            ->and($statements->first()->started_at)->not->toBeNull();
    }

    expect($this->it->sinkCount())->toBe(2);
});

test('the migration session carries the migration limits and, on PostgreSQL 14+, watches its client', function () {
    $w = $this->world;

    config(['queryproxy.migrations.lock_timeout' => 7, 'queryproxy.migrations.timeout' => 3600]);

    // The session is gone afterwards, so the migration records its own limits.
    foreach (['statement_timeout', 'lock_timeout', 'idle_in_transaction_session_timeout'] as $setting) {
        $w->publish("INSERT INTO {sink} SELECT setting::bigint FROM pg_settings WHERE name = '{$setting}'");
    }

    $run = $w->apply();

    // statement_timeout is the migration timeout minus five seconds; all of them are SET LOCAL.
    expect($run->status)->toBe(MigrationRunStatus::Succeeded)
        ->and(collect($this->it->admin()->select('SELECT n FROM '.$this->it->table('sink')))->pluck('n')->map(fn ($n) => (int) $n)->sort()->values()->all())
        ->toBe([7000, 60000, 3_595_000]);

    $version = (int) $this->it->admin()->selectOne("SELECT current_setting('server_version_num') AS v")->v;

    if ($version >= 140000) {
        $w->publish("INSERT INTO {sink} SELECT setting::bigint FROM pg_settings WHERE name = 'client_connection_check_interval'");
        $w->apply();

        expect(collect($this->it->admin()->select('SELECT n FROM '.$this->it->table('sink')))->pluck('n')->map(fn ($n) => (int) $n)->contains(10000))->toBeTrue();
    }
});

test('the started record is committed before the statement reaches the target', function () {
    $w = $this->world;
    $seen = [];

    // Fires when the target has run the statement, before the executor writes its outcome.
    DB::listen(function (QueryExecuted $query) use (&$seen) {
        if (str_starts_with($query->connectionName, 'queryproxy_target_') && str_contains($query->sql, 'INSERT INTO')) {
            $seen[] = DB::table('migration_statement_executions')->pluck('status')->all();
        }
    });

    $w->publish('INSERT INTO {sink} VALUES (1)');
    $w->apply();

    expect($seen)->toBe([['started']]);
});
