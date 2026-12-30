<?php

/*
 * Stopping a migration run and resolving what it leaves (ADR-031, Faz 09) on a
 * real PostgreSQL, MySQL or MariaDB target. The worker is a child process
 * running the real MigrationExecutor (step_process.php); the stop request is
 * made from this process through the real MigrationStopService and
 * BackendCanceller, so the signal really travels to the target session.
 *
 * Group "integration"; skipped without QUERYPROXY_IT_* or on another driver.
 */

use App\Enums\DbDriver;
use App\Enums\MigrationLockReason;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStatementStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationStopMode;
use App\Enums\MigrationTargetState;
use App\Models\AuditLog;
use App\Models\MigrationStatementExecution;
use App\Models\MigrationStep;
use App\Models\User;
use App\Services\Approvals\MigrationRunApprovalService;
use App\Services\Execution\BackendCanceller;
use App\Services\Migrations\MigrationExecutor;
use App\Services\Migrations\MigrationRunService;
use App\Services\Migrations\MigrationStopService;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;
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
    config(['queryproxy.migrations.enabled' => true]);

    $this->it = IntegrationTarget::start(nums: true);
    $this->world = MigrationItWorld::make($this->it);
    $this->worker = null;
});

afterEach(function () {
    if (isset($this->worker) && $this->worker->isRunning()) {
        $this->worker->stop(1, 9);
    }

    if (isset($this->it)) {
        // A statement still running on the target would hold the tables the fixtures drop.
        foreach (MigrationStep::query()->whereNotNull('backend_pid')->pluck('backend_pid') as $pid) {
            try {
                IntegrationTarget::driver() === DbDriver::Pgsql
                    ? $this->it->admin()->select('SELECT pg_terminate_backend(?)', [(int) $pid])
                    : $this->it->admin()->unprepared('KILL '.(int) $pid);
            } catch (Throwable) {
                // Already gone.
            }
        }

        $this->it->stop();
    }
});

function onPostgres(): bool
{
    return IntegrationTarget::driver() === DbDriver::Pgsql;
}

/** Wait until the worker has recorded statement $ordinal as started and the target session of the step is stored. */
function waitForStatement(MigrationStep $step, Process $worker, int $ordinal, float $seconds = 30): bool
{
    $deadline = microtime(true) + $seconds;

    do {
        usleep(100_000);

        $started = MigrationStatementExecution::query()->where('step_id', $step->id)->where('ordinal', $ordinal)->where('status', MigrationStatementStatus::Started->value)->exists()
            && MigrationStep::query()->whereKey($step->id)->whereNotNull('backend_pid')->exists();
    } while (! $started && $worker->isRunning() && microtime(true) < $deadline);

    return $started;
}

/** Start a worker on the first step of the world's approved apply run and wait for statement $ordinal to run on the target. */
function startWorkerAt(object $test, int $ordinal): MigrationStep
{
    $run = $test->world->approveApply();
    $step = $test->world->step($run, 1);

    $test->worker = StepProcess::start($step);

    expect(waitForStatement($step, $test->worker, $ordinal))->toBeTrue(StepProcess::describe($test->worker));

    // The statement is recorded before it is sent: give it the moment it needs to be on the server.
    usleep(700_000);

    return $step->refresh();
}

test('a kill stops a running pg_sleep within five seconds: the transaction is rolled back and the target is ready again', function () {
    if (! onPostgres()) {
        $this->markTestSkipped('PostgreSQL only.');
    }

    $w = $this->world;
    $w->publish('CREATE TABLE {m1} (id INT NOT NULL PRIMARY KEY); SELECT pg_sleep(60)');

    $step = startWorkerAt($this, 2);
    $run = $step->run;

    expect($this->it->statementRunning((int) $step->backend_pid))->toBeTrue();

    $startedAt = microtime(true);

    app(MigrationStopService::class)->request($run, $w->dba, MigrationStopMode::Kill);

    expect(StepProcess::waitForExit($this->worker, 5))->toBeTrue(StepProcess::describe($this->worker));

    $elapsed = microtime(true) - $startedAt;
    $step->refresh();
    $target = $w->target->fresh();

    expect($elapsed)->toBeLessThan(5.0)
        ->and($step->status)->toBe(MigrationStepStatus::NotApplied)
        ->and($step->statements->pluck('status.value')->all())->toBe(['rolled_back', 'cancelled'])
        ->and($run->fresh()->status)->toBe(MigrationRunStatus::Stopped)
        ->and($target->state)->toBe(MigrationTargetState::Ready)
        ->and($target->active_run_id)->toBeNull()
        ->and($this->it->tableExists('m1'))->toBeFalse()
        ->and($this->it->sessionExists((int) $step->backend_pid, $step->backend_session))->toBeFalse()
        ->and($w->ledger())->toBe([])
        ->and($w->pending())->toBe([1]);

    expect(AuditLog::where('action', 'migration_run.stopped')->sole()->metadata)->toMatchArray(['mode' => 'kill', 'outcome' => 'not_applied', 'target' => 'ready'])
        ->and(AuditLog::where('action', 'migration_target.locked')->count())->toBe(0);

    // Ready means ready: a new run opens at once.
    expect(app(MigrationRunService::class)->requestApply($w->target, $w->writer)->from_sequence)->toBe(1);
});

test('stopping after the statement lets the running one finish, runs none after it and rolls the PostgreSQL transaction back', function () {
    if (! onPostgres()) {
        $this->markTestSkipped('PostgreSQL only.');
    }

    $w = $this->world;
    $w->publish('CREATE TABLE {m1} (id INT NOT NULL PRIMARY KEY); SELECT pg_sleep(4); CREATE TABLE {m2} (id INT NOT NULL PRIMARY KEY)');

    $step = startWorkerAt($this, 2);

    app(MigrationStopService::class)->request($step->run, $w->dba, MigrationStopMode::AfterStatement);

    expect(StepProcess::waitForExit($this->worker, 20))->toBeTrue(StepProcess::describe($this->worker));

    $step->refresh();

    expect($step->status)->toBe(MigrationStepStatus::NotApplied)
        // The sleep ran to its end; the third statement was recorded as intent and never sent.
        ->and($step->statements->pluck('status.value')->all())->toBe(['rolled_back', 'rolled_back', 'cancelled'])
        ->and($step->run->fresh()->status)->toBe(MigrationRunStatus::Stopped)
        ->and($w->target->fresh()->state)->toBe(MigrationTargetState::Ready)
        ->and($this->it->tableExists('m1'))->toBeFalse()
        ->and($this->it->tableExists('m2'))->toBeFalse();
});

test('a stop asked for while the last statement of a PostgreSQL transaction runs rolls it back instead of committing', function () {
    if (! onPostgres()) {
        $this->markTestSkipped('PostgreSQL only.');
    }

    $w = $this->world;
    $w->publish('CREATE TABLE {m1} (id INT NOT NULL PRIMARY KEY); SELECT pg_sleep(4)');

    $step = startWorkerAt($this, 2);

    app(MigrationStopService::class)->request($step->run, $w->dba, MigrationStopMode::AfterStatement);

    expect(StepProcess::waitForExit($this->worker, 20))->toBeTrue(StepProcess::describe($this->worker));

    $step->refresh();

    expect($step->status)->toBe(MigrationStepStatus::NotApplied)
        ->and($step->statements->pluck('status.value')->all())->toBe(['rolled_back', 'rolled_back'])
        ->and($step->run->fresh()->status)->toBe(MigrationRunStatus::Stopped)
        ->and($w->target->fresh()->state)->toBe(MigrationTargetState::Ready)
        ->and($this->it->tableExists('m1'))->toBeFalse()
        ->and($w->ledger())->toBe([]);
});

test('a cancelled CREATE INDEX CONCURRENTLY is unknown, not "not applied": the invalid index stays on the target', function () {
    if (! onPostgres()) {
        $this->markTestSkipped('PostgreSQL only.');
    }

    $w = $this->world;
    $w->publish('CREATE INDEX CONCURRENTLY {sink}_n_idx ON {sink} (n)');
    $index = $this->it->table('sink').'_n_idx';

    // An open transaction that wrote to the table keeps the index build waiting, so there is something to cancel.
    $blocker = $this->it->session('blocker');
    $blocker->beginTransaction();
    $blocker->unprepared($this->it->sql('INSERT INTO {sink} VALUES (1)'));

    // The worker must not give up on the lock before the stop arrives.
    putenv('QUERYPROXY_MIGRATION_LOCK_TIMEOUT=120');
    $_ENV['QUERYPROXY_MIGRATION_LOCK_TIMEOUT'] = '120';

    try {
        $step = startWorkerAt($this, 1);
    } finally {
        putenv('QUERYPROXY_MIGRATION_LOCK_TIMEOUT');
        unset($_ENV['QUERYPROXY_MIGRATION_LOCK_TIMEOUT']);
    }

    // The index is in the catalog from the first of the build's transactions on.
    $deadline = microtime(true) + 10;

    while ($this->it->admin()->selectOne('SELECT to_regclass(?) AS oid', [$index])->oid === null && microtime(true) < $deadline) {
        usleep(100_000);
    }

    app(MigrationStopService::class)->request($step->run, $w->dba, MigrationStopMode::Kill);

    expect(StepProcess::waitForExit($this->worker, 10))->toBeTrue(StepProcess::describe($this->worker));

    $blocker->rollBack();
    $step->refresh();
    $invalid = $this->it->admin()->selectOne('SELECT indisvalid FROM pg_index WHERE indexrelid = to_regclass(?)', [$index]);

    expect($invalid)->not->toBeNull()
        ->and($invalid->indisvalid)->toBeFalse()
        ->and($step->status)->toBe(MigrationStepStatus::Unknown)
        ->and($step->statements->pluck('status.value')->all())->toBe(['unknown'])
        ->and($step->error_message)->toContain('INVALID index')
        ->and($w->target->fresh()->state)->toBe(MigrationTargetState::Locked);
});

test('a kill that could not be delivered can be asked for again and then cancels the running statement', function () {
    $w = $this->world;
    $w->publish(onPostgres() ? 'SELECT pg_sleep(60)' : $this->it->heavyWrite());

    $step = startWorkerAt($this, 1);

    // The first signal does not get through, as when the target accepts no further connection.
    $this->partialMock(BackendCanceller::class, fn ($mock) => $mock->shouldReceive('cancel')->andReturnFalse());

    $first = app(MigrationStopService::class)->request($step->run, $w->dba, MigrationStopMode::Kill);

    expect($first->signalFailed())->toBeTrue()
        ->and($this->it->statementRunning((int) $step->backend_pid))->toBeTrue();

    app()->forgetInstance(BackendCanceller::class);

    $second = app(MigrationStopService::class)->request($step->run->fresh(), $w->dba, MigrationStopMode::Kill);

    expect($second->signalled)->toBeTrue()
        ->and(StepProcess::waitForExit($this->worker, 10))->toBeTrue(StepProcess::describe($this->worker))
        ->and($step->run->fresh()->status)->toBe(MigrationRunStatus::Stopped)
        ->and($this->it->statementRunning((int) $step->backend_pid))->toBeFalse()
        ->and(AuditLog::where('action', 'migration_run.stop_signalled')->orderBy('id')->get()->pluck('metadata.signalled')->all())->toBe([false, true]);
});

test('stopping after the statement on MySQL or MariaDB: the running statement ends, the next does not run, the step is partial and the target is locked', function () {
    if (onPostgres()) {
        $this->markTestSkipped('MySQL and MariaDB only.');
    }

    $w = $this->world;
    $w->publish('INSERT INTO {sink} VALUES (1); SELECT SLEEP(4); INSERT INTO {sink} VALUES (3)');

    $step = startWorkerAt($this, 2);

    app(MigrationStopService::class)->request($step->run, $w->dba, MigrationStopMode::AfterStatement);

    expect(StepProcess::waitForExit($this->worker, 20))->toBeTrue(StepProcess::describe($this->worker));

    $step->refresh();
    $target = $w->target->fresh();

    expect($step->status)->toBe(MigrationStepStatus::Partial)
        ->and($step->statements->pluck('status.value')->all())->toBe(['succeeded', 'succeeded', 'cancelled'])
        ->and($step->run->fresh()->status)->toBe(MigrationRunStatus::Stopped)
        ->and($target->state)->toBe(MigrationTargetState::Locked)
        ->and($target->locked_reason)->toBe(MigrationLockReason::Cancelled)
        ->and($target->locked_step_id)->toBe($step->id)
        // Statement 1 is on the target, statement 3 never ran.
        ->and($this->it->sinkCount())->toBe(1)
        ->and($w->ledger())->toBe([]);

    expect(AuditLog::where('action', 'migration_run.stopped')->sole()->metadata)->toMatchArray(['mode' => 'after_statement', 'outcome' => 'partial', 'target' => 'locked', 'applied_statements' => 2])
        ->and(AuditLog::where('action', 'migration_target.locked')->sole()->metadata)->toMatchArray(['reason' => 'cancelled']);

    // Locked until a dba resolves it.
    expect(fn () => app(MigrationRunService::class)->requestApply($w->target, $w->dba))->toThrow(ValidationException::class);
});

test('a kill on MySQL or MariaDB cancels the running statement; whether it took effect is not claimed, so the step is unknown and the target locked', function () {
    if (onPostgres()) {
        $this->markTestSkipped('MySQL and MariaDB only.');
    }

    $w = $this->world;
    $w->publish('INSERT INTO {sink} VALUES (1); '.$this->it->heavyWrite());

    $step = startWorkerAt($this, 2);

    expect($this->it->statementRunning((int) $step->backend_pid))->toBeTrue();

    $startedAt = microtime(true);

    app(MigrationStopService::class)->request($step->run, $w->dba, MigrationStopMode::Kill);

    expect(StepProcess::waitForExit($this->worker, 10))->toBeTrue(StepProcess::describe($this->worker));

    $step->refresh();
    $target = $w->target->fresh();

    expect(microtime(true) - $startedAt)->toBeLessThan(5.0)
        ->and($step->status)->toBe(MigrationStepStatus::Unknown)
        ->and($step->statements->pluck('status.value')->all())->toBe(['succeeded', 'unknown'])
        ->and($step->run->fresh()->status)->toBe(MigrationRunStatus::Stopped)
        ->and($target->state)->toBe(MigrationTargetState::Locked)
        ->and($target->locked_reason)->toBe(MigrationLockReason::Cancelled)
        ->and($this->it->statementRunning((int) $step->backend_pid))->toBeFalse()
        ->and($this->it->sinkCount())->toBe(1);
});

/** A dba who is not the one that opens a retry run, to approve it. */
function secondDba(IntegrationTarget $it): User
{
    $dba = User::factory()->create();
    $it->team->users()->attach($dba, ['role' => 'dba']);

    return $dba;
}

/**
 * The state a stop or a dead worker leaves behind, written the way the executor
 * writes it: the approved run is failed, its step is $outcome with the given
 * statements, and the target is locked on it. The statements that "succeeded"
 * are really on the target (the test puts their effect there).
 *
 * @param  array<int, MigrationStatementStatus>  $statements
 */
function leaveLocked(MigrationItWorld $w, MigrationStepStatus $outcome, array $statements): MigrationStep
{
    $run = $w->approveApply();
    $step = $w->step($run, 1);

    foreach ($statements as $ordinal => $status) {
        $record = new MigrationStatementExecution;
        $record->forceFill(['step_id' => $step->id, 'ordinal' => $ordinal, 'status' => $status, 'started_at' => now(), 'finished_at' => now(), 'duration_ms' => 5, 'affected_rows' => 1])->save();
    }

    $step->forceFill(['status' => $outcome, 'finished_at' => now(), 'started_at' => now()])->save();
    $run->forceFill(['status' => MigrationRunStatus::Failed, 'finished_at' => now()])->save();
    $w->target->forceFill([
        'state' => MigrationTargetState::Locked,
        'active_run_id' => null,
        'locked_reason' => MigrationLockReason::Unknown,
        'locked_step_id' => $step->id,
        'locked_at' => now(),
    ])->save();

    return $step->refresh();
}

test('retrying an unknown migration on MySQL or MariaDB opens a run that waits for approval and starts at the first statement not recorded as succeeded', function () {
    if (onPostgres()) {
        $this->markTestSkipped('MySQL and MariaDB only.');
    }

    $w = $this->world;
    $w->publish('INSERT INTO {sink} VALUES (1); INSERT INTO {sink} VALUES (2); INSERT INTO {sink} VALUES (3)');

    $old = leaveLocked($w, MigrationStepStatus::Unknown, [1 => MigrationStatementStatus::Succeeded, 2 => MigrationStatementStatus::Unknown]);
    // Statement 1 really is on the target; statement 2 may or may not be, and the dba decided to run it again.
    $this->it->admin()->unprepared($this->it->sql('INSERT INTO {sink} VALUES (1)'));

    $retry = app(MigrationRunService::class)->requestRetry($w->target, $w->dba);

    expect($retry->status)->toBe(MigrationRunStatus::Pending)
        ->and($retry->retry_of_run_id)->toBe($old->run_id)
        ->and($w->target->fresh()->state)->toBe(MigrationTargetState::Locked)
        ->and(AuditLog::where('action', 'migration_run.retried')->sole()->metadata)->toMatchArray(['resume_ordinal' => 2]);

    app(MigrationRunApprovalService::class)->approve($retry, secondDba($this->it));

    $new = $retry->steps()->first();

    expect(app(MigrationExecutor::class)->execute($new, 'it-worker'))->toBeTrue();

    $new->refresh();

    expect($new->status)->toBe(MigrationStepStatus::Applied)
        ->and($new->statements->pluck('ordinal')->all())->toBe([1, 2, 3])
        ->and($new->statements->pluck('status.value')->unique()->all())->toBe(['succeeded'])
        // Statement 1 was not run again: the carried record is the one of the earlier attempt.
        ->and($new->statements->first()->started_at->equalTo(MigrationStatementExecution::query()->where('step_id', $old->id)->where('ordinal', 1)->sole()->started_at))->toBeTrue()
        ->and($this->it->sinkCount())->toBe(3)
        ->and($retry->fresh()->status)->toBe(MigrationRunStatus::Succeeded)
        ->and($w->target->fresh()->state)->toBe(MigrationTargetState::Ready)
        ->and($w->target->fresh()->locked_step_id)->toBeNull()
        ->and($w->ledger())->toBe([1]);
});

test('a retry that is stopped before it starts leaves the next retry resuming after what is already on MySQL or MariaDB', function () {
    if (onPostgres()) {
        $this->markTestSkipped('MySQL and MariaDB only.');
    }

    $w = $this->world;
    $w->publish('INSERT INTO {sink} VALUES (1); SELECT SLEEP(4); INSERT INTO {sink} VALUES (3)');

    $step = startWorkerAt($this, 2);
    app(MigrationStopService::class)->request($step->run, $w->dba, MigrationStopMode::AfterStatement);

    expect(StepProcess::waitForExit($this->worker, 20))->toBeTrue(StepProcess::describe($this->worker))
        ->and($this->it->sinkCount())->toBe(1);

    $first = app(MigrationRunService::class)->requestRetry($w->target, $w->dba);
    app(MigrationRunApprovalService::class)->approve($first, secondDba($this->it));
    app(MigrationStopService::class)->request($first->refresh(), $w->dba, MigrationStopMode::AfterStatement);
    app(MigrationExecutor::class)->execute($first->steps()->first(), 'it-worker');

    $second = app(MigrationRunService::class)->requestRetry($w->target, $w->dba);
    app(MigrationRunApprovalService::class)->approve($second, secondDba($this->it));
    app(MigrationExecutor::class)->execute($second->steps()->first(), 'it-worker');

    // Statement 1 ran once, in the first attempt; only statement 3 was left.
    expect($this->it->sinkCount())->toBe(2)
        ->and($second->steps()->first()->status)->toBe(MigrationStepStatus::Applied)
        ->and($first->steps()->first()->status)->toBe(MigrationStepStatus::Partial)
        ->and($first->steps()->first()->statements->pluck('status.value')->all())->toBe(['succeeded', 'succeeded'])
        ->and($w->target->fresh()->state)->toBe(MigrationTargetState::Ready);
});

test('retrying a PostgreSQL migration that was rolled back starts at its first statement', function () {
    if (! onPostgres()) {
        $this->markTestSkipped('PostgreSQL only.');
    }

    $w = $this->world;
    $w->publish('CREATE TABLE {m1} (id INT NOT NULL PRIMARY KEY); INSERT INTO {m1} VALUES (1)');

    leaveLocked($w, MigrationStepStatus::NotApplied, [1 => MigrationStatementStatus::RolledBack, 2 => MigrationStatementStatus::Failed]);

    $retry = app(MigrationRunService::class)->requestRetry($w->target, $w->dba);

    expect(AuditLog::where('action', 'migration_run.retried')->sole()->metadata)->not->toHaveKey('resume_ordinal');

    app(MigrationRunApprovalService::class)->approve($retry, secondDba($this->it));
    app(MigrationExecutor::class)->execute($retry->steps()->first(), 'it-worker');

    expect($retry->steps()->first()->status)->toBe(MigrationStepStatus::Applied)
        ->and($retry->steps()->first()->statements->pluck('status.value')->all())->toBe(['succeeded', 'succeeded'])
        ->and($this->it->tableExists('m1'))->toBeTrue()
        ->and($w->target->fresh()->state)->toBe(MigrationTargetState::Ready)
        ->and($w->ledger())->toBe([1]);
});
