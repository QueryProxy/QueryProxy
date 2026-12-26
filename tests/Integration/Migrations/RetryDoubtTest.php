<?php

/*
 * A retry does not clear an earlier `unknown` (ADR-031) on a real PostgreSQL,
 * MySQL or MariaDB target. The earlier attempt is written as the executor
 * leaves it, with its effect really on the target; the retries run the real
 * MigrationExecutor and fail there. However they fail, the step stays
 * `unknown` until there is proof the earlier attempt was not applied, or a dba
 * resolves it.
 *
 * Group "integration"; skipped without QUERYPROXY_IT_* or on another driver.
 */

use App\Enums\DbDriver;
use App\Enums\MigrationLockReason;
use App\Enums\MigrationStatementStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationTargetState;
use App\Models\MigrationStatementExecution;
use App\Models\MigrationStep;
use App\Models\User;
use App\Services\Approvals\MigrationRunApprovalService;
use App\Services\Migrations\MigrationExecutor;
use App\Services\Migrations\MigrationReaper;
use App\Services\Migrations\MigrationResolutionService;
use App\Services\Migrations\MigrationRunService;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\Integration\IntegrationTarget;
use Tests\Integration\Migrations\MigrationItWorld;
use Tests\Integration\Migrations\StepProcess;

beforeEach(function () {
    if (! IntegrationTarget::configured()) {
        IntegrationTarget::failIfRequired('the server is not configured.');
        $this->markTestSkipped(IntegrationTarget::SKIP_MESSAGE);
    }

    if (IntegrationTarget::flavor() !== '' || ! in_array(IntegrationTarget::driver(), [DbDriver::Pgsql, DbDriver::Mysql, DbDriver::Mariadb], true)) {
        $this->markTestSkipped('PostgreSQL, MySQL and MariaDB only.');
    }

    Notification::fake();
    config(['queryproxy.migrations.enabled' => true, 'queryproxy.migrations.lock_timeout' => 1]);

    $this->it = IntegrationTarget::start(nums: true);
    $this->world = MigrationItWorld::make($this->it);
    $this->otherDba = User::factory()->create();
    $this->it->team->users()->attach($this->otherDba, ['role' => 'dba']);
    $this->releaseLock = null;
});

afterEach(function () {
    if (isset($this->releaseLock)) {
        ($this->releaseLock)();
    }

    if (isset($this->it)) {
        $this->it->stop();
    }
});

function targetIsPostgres(): bool
{
    return IntegrationTarget::driver() === DbDriver::Pgsql;
}

/** On PostgreSQL, run $sql in a transaction of its own and end it as asked; its id is what an attempt stores. */
function targetTransaction(IntegrationTarget $it, string $sql, bool $commit): string
{
    $admin = $it->admin();
    $admin->beginTransaction();
    $admin->unprepared($sql);
    $xid = (string) $admin->selectOne('SELECT pg_current_xact_id()::text AS xid')->xid;
    $commit ? $admin->commit() : $admin->rollBack();

    return $xid;
}

/**
 * The first attempt of the one published migration, ended `unknown` with its
 * first statement in doubt and the target locked on it.
 */
function attemptInDoubt(MigrationItWorld $w, ?string $xid = null): MigrationStep
{
    $run = $w->approveApply();
    $step = $w->step($run, 1);

    $record = new MigrationStatementExecution;
    $record->forceFill(['step_id' => $step->id, 'ordinal' => 1, 'status' => MigrationStatementStatus::Unknown, 'started_at' => now(), 'finished_at' => now()])->save();

    $step->forceFill(['status' => MigrationStepStatus::Unknown, 'pg_xid' => $xid, 'started_at' => now(), 'finished_at' => now()])->save();
    $run->forceFill(['status' => 'failed', 'finished_at' => now()])->save();
    $w->target->forceFill([
        'state' => MigrationTargetState::Locked,
        'active_run_id' => null,
        'locked_reason' => MigrationLockReason::Unknown,
        'locked_step_id' => $step->id,
        'locked_at' => now(),
    ])->save();

    return $step->refresh();
}

/** The dba's retry, approved by the other dba; the step waits for its worker. */
function approvedRetryStep(object $test): MigrationStep
{
    $retry = app(MigrationRunService::class)->requestRetry($test->world->target, $test->world->dba);
    app(MigrationRunApprovalService::class)->approve($retry, $test->otherDba);

    return $retry->steps()->first();
}

function retryOnTarget(object $test): MigrationStep
{
    $step = approvedRetryStep($test);
    app(MigrationExecutor::class)->execute($step, 'it-worker');

    return $step->refresh();
}

/** Another session holds the sink so that no row can be written; returns how to let go. */
function holdSink(IntegrationTarget $it): Closure
{
    $blocker = $it->session('blocker');
    $sink = $it->table('sink');

    if (targetIsPostgres()) {
        $blocker->beginTransaction();
        $blocker->unprepared("LOCK TABLE {$sink} IN ACCESS EXCLUSIVE MODE");

        return function () use ($blocker): void {
            if ($blocker->transactionLevel() > 0) {
                $blocker->rollBack();
            }
        };
    }

    $blocker->unprepared("LOCK TABLES {$sink} WRITE");

    return fn () => $blocker->unprepared('UNLOCK TABLES');
}

/** The step says `unknown`, names what happened now and what is still open, and the target is locked on it. */
function expectStillUnknown(object $test, MigrationStep $step, string $error): void
{
    $target = $test->world->target->fresh();

    expect($step->status)->toBe(MigrationStepStatus::Unknown)
        ->and($step->error_message)->toMatch($error)
        ->and($step->error_message)->toContain('What the earlier attempt left on the target is still not established.')
        ->and($target->state)->toBe(MigrationTargetState::Locked)
        ->and($target->locked_reason)->toBe(MigrationLockReason::Unknown)
        ->and($target->locked_step_id)->toBe($step->id)
        ->and($test->world->ledger())->toBe([]);
}

test('an INSERT already on the target: retries that time out stay unknown, and one that succeeds is applied', function () {
    $w = $this->world;
    $w->publish('INSERT INTO {sink} VALUES (1)');
    $insert = $this->it->sql('INSERT INTO {sink} VALUES (1)');

    if (targetIsPostgres()) {
        attemptInDoubt($w, targetTransaction($this->it, $insert, commit: true));
    } else {
        $this->it->admin()->unprepared($insert);
        attemptInDoubt($w);
    }

    $this->releaseLock = holdSink($this->it);

    expectStillUnknown($this, retryOnTarget($this), '/lock (wait )?timeout/i');
    // The second retry reads the chain: the first one's own transaction says nothing about the earlier attempt.
    expectStillUnknown($this, retryOnTarget($this), '/lock (wait )?timeout/i');

    ($this->releaseLock)();
    $this->releaseLock = null;

    $step = retryOnTarget($this);

    expect($step->status)->toBe(MigrationStepStatus::Applied)
        ->and($step->error_message)->toBeNull()
        ->and($w->target->fresh()->state)->toBe(MigrationTargetState::Ready)
        ->and($w->ledger())->toBe([1])
        // Twice: what the dba was told could happen, and chose.
        ->and($this->it->sinkCount())->toBe(2);
});

test('a table the earlier attempt created: "already exists" keeps the step unknown, and the dba can still mark it applied', function () {
    $w = $this->world;
    $w->publish('CREATE TABLE {m1} (id INT NOT NULL PRIMARY KEY)');
    $create = $w->sql('CREATE TABLE {m1} (id INT NOT NULL PRIMARY KEY)');

    if (targetIsPostgres()) {
        attemptInDoubt($w, targetTransaction($this->it, $create, commit: true));
    } else {
        $this->it->admin()->unprepared($create);
        attemptInDoubt($w);
    }

    expectStillUnknown($this, retryOnTarget($this), '/already exists/i');
    expectStillUnknown($this, retryOnTarget($this), '/already exists/i');

    $resolutions = app(MigrationResolutionService::class);

    expect(fn () => $resolutions->unlockProvenApplied($w->target, $w->dba))->toThrow(ValidationException::class);

    expect($resolutions->markApplied($w->target, $w->dba)->status)->toBe(MigrationStepStatus::ResolvedApplied)
        ->and($w->target->fresh()->state)->toBe(MigrationTargetState::Ready)
        ->and($w->ledger())->toBe([1]);
});

test('a retry whose second statement fails stays unknown: rolled back on PostgreSQL, resumed after the first on MySQL and MariaDB', function () {
    $w = $this->world;
    $w->publish('INSERT INTO {sink} VALUES (1); CREATE TABLE {m1} (id INT NOT NULL PRIMARY KEY)');
    $create = $w->sql('CREATE TABLE {m1} (id INT NOT NULL PRIMARY KEY)');
    $this->it->admin()->unprepared($create);

    attemptInDoubt($w, targetIsPostgres() ? targetTransaction($this->it, $this->it->sql('INSERT INTO {sink} VALUES (1)'), commit: true) : null);

    $step = retryOnTarget($this);

    expectStillUnknown($this, $step, '/already exists/i');
    expect($step->statements->pluck('status.value')->all())->toBe([targetIsPostgres() ? 'rolled_back' : 'succeeded', 'failed']);

    $next = retryOnTarget($this);

    expectStillUnknown($this, $next, '/already exists/i');
    // One row either way. PostgreSQL: the earlier one, both retries rolled back. MySQL / MariaDB: the first
    // retry's, which the second did not write again.
    expect($this->it->sinkCount())->toBe(1);
});

test('PostgreSQL: a retry killed before COMMIT stays unknown although its own transaction is proved rolled back', function () {
    if (! targetIsPostgres()) {
        $this->markTestSkipped('PostgreSQL only.');
    }

    $w = $this->world;
    $w->publish('INSERT INTO {sink} VALUES (1)');
    attemptInDoubt($w, targetTransaction($this->it, $this->it->sql('INSERT INTO {sink} VALUES (1)'), commit: true));

    $step = approvedRetryStep($this);
    $worker = StepProcess::start($step, 'before_commit');
    expect(StepProcess::waitForExit($worker))->toBeTrue(StepProcess::describe($worker));

    // Time passes: the worker has been silent for minutes and its lease is out.
    MigrationStep::query()->whereKey($step->id)->update(['heartbeat_at' => now()->subMinutes(5), 'lease_expires_at' => now()->subMinute()]);

    $deadline = microtime(true) + 10;

    while (app(MigrationReaper::class)->reap()['settled'] === 0 && microtime(true) < $deadline) {
        usleep(200_000);
    }

    $step->refresh();

    expectStillUnknown($this, $step, '/rolled it back/');
    expect($step->statements->pluck('status.value')->all())->toBe(['rolled_back'])
        ->and($this->it->sinkCount())->toBe(1);
});

test('PostgreSQL: with the earlier transaction proved aborted, a retry that fails is not applied as before', function () {
    if (! targetIsPostgres()) {
        $this->markTestSkipped('PostgreSQL only.');
    }

    $w = $this->world;
    $w->publish('INSERT INTO {sink} VALUES (1)');
    attemptInDoubt($w, targetTransaction($this->it, $this->it->sql('INSERT INTO {sink} VALUES (1)'), commit: false));

    $this->releaseLock = holdSink($this->it);

    $step = retryOnTarget($this);

    expect($step->status)->toBe(MigrationStepStatus::NotApplied)
        ->and($step->error_message)->toMatch('/lock timeout/i')
        ->and($step->error_message)->not->toContain('earlier attempt')
        ->and($w->target->fresh()->state)->toBe(MigrationTargetState::Locked)
        ->and($w->target->fresh()->locked_reason)->toBe(MigrationLockReason::Failed);
});
