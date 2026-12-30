<?php

/*
 * The migration reaper on a real PostgreSQL target (ADR-031, Faz 08). A worker
 * is a child process running the real MigrationExecutor (step_process.php) that
 * is killed with SIGKILL, from outside or by itself at a chosen moment; the
 * reaper then reads the target: pg_xact_status for a transaction, the session
 * list for what still runs. The application database is a throwaway SQLite file.
 *
 * Group "integration"; skipped without QUERYPROXY_IT_* or on another driver.
 */

use App\Enums\DbDriver;
use App\Enums\MigrationLockReason;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationStopMode;
use App\Enums\MigrationTargetState;
use App\Models\AuditLog;
use App\Models\MigrationStep;
use App\Services\Migrations\MigrationExecutor;
use App\Services\Migrations\MigrationReaper;
use App\Services\Migrations\MigrationStopService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Integration\IntegrationTarget;
use Tests\Integration\Migrations\MigrationItWorld;
use Tests\Integration\Migrations\StepProcess;

beforeEach(function () {
    if (! IntegrationTarget::configured()) {
        IntegrationTarget::failIfRequired('the server is not configured.');
        $this->markTestSkipped(IntegrationTarget::SKIP_MESSAGE);
    }

    if (IntegrationTarget::driver() !== DbDriver::Pgsql || IntegrationTarget::flavor() !== '') {
        $this->markTestSkipped('PostgreSQL only.');
    }

    Notification::fake();
    config(['queryproxy.migrations.enabled' => true]);

    $this->it = IntegrationTarget::start(nums: true);
    $this->world = MigrationItWorld::make($this->it);
});

afterEach(function () {
    if (isset($this->it)) {
        $this->it->stop();
    }
});

/** Time passes: the worker has been silent for minutes and its lease is out. */
function silenceStep(MigrationStep $step, bool $leaseOut = true): void
{
    MigrationStep::query()->whereKey($step->id)->update(array_filter([
        'heartbeat_at' => now()->subMinutes(5),
        'lease_expires_at' => $leaseOut ? now()->subMinute() : null,
    ]));
}

/** The target's session of the killed worker goes away on its own once the server sees the closed socket. */
function waitUntilSessionGone(IntegrationTarget $it, MigrationStep $step, float $seconds = 10): bool
{
    $deadline = microtime(true) + $seconds;

    while ($it->sessionExists((int) $step->backend_pid, $step->backend_session) && microtime(true) < $deadline) {
        usleep(100_000);
    }

    return ! $it->sessionExists((int) $step->backend_pid, $step->backend_session);
}

test('killed after COMMIT and before `applied` was written: the reaper writes applied from pg_xact_status and the target stays locked', function () {
    $w = $this->world;

    $w->publish('CREATE TABLE {m1} (id INT NOT NULL PRIMARY KEY); INSERT INTO {m1} VALUES (1)');
    $w->publish('CREATE TABLE {m2} (id INT NOT NULL PRIMARY KEY)');
    $run = $w->approveApply();
    $step = $w->step($run, 1);

    $worker = StepProcess::start($step, 'after_commit');
    expect(StepProcess::waitForExit($worker))->toBeTrue(StepProcess::describe($worker));

    $step->refresh();

    // The worker died with the COMMIT acknowledged and nothing written about it.
    expect($step->status)->toBe(MigrationStepStatus::Committing)
        ->and($step->pg_xid)->toMatch('/^\d+$/')
        ->and($this->it->tableExists('m1'))->toBeTrue()
        ->and(waitUntilSessionGone($this->it, $step))->toBeTrue();

    // R1: the lease is still valid, only the heartbeat is silent and the session is gone.
    silenceStep($step, leaseOut: false);

    $result = app(MigrationReaper::class)->reap();

    $step->refresh();
    $target = $w->target->fresh();

    expect($result['settled'])->toBe(1)
        ->and($step->status)->toBe(MigrationStepStatus::Applied)
        ->and($step->statements->pluck('status.value')->unique()->all())->toBe(['succeeded'])
        ->and($w->ledger())->toBe([1])
        ->and($w->pending())->toBe([2])
        ->and($run->fresh()->status)->toBe(MigrationRunStatus::Failed)
        ->and($target->state)->toBe(MigrationTargetState::Locked)
        ->and($target->locked_reason)->toBe(MigrationLockReason::Interrupted)
        // The second migration did not run, and nothing will run it by itself.
        ->and($this->it->tableExists('m2'))->toBeFalse()
        ->and($w->step($run, 2)->status)->toBe(MigrationStepStatus::Pending);

    $verified = AuditLog::where('action', 'migration_run.step_verified')->sole()->metadata;

    expect($verified['xid'])->toBe($step->pg_xid)
        ->and($verified['proof'])->toBe('pg_xact_status');

    // A second pass finds nothing to do, and a new run is refused while the target is locked.
    expect(app(MigrationReaper::class)->reap())->toBe(['settled' => 0, 'deferred' => 0, 'redispatched' => 0]);
});

test('killed before COMMIT: the target rolled the transaction back and the step is not applied', function () {
    $w = $this->world;

    $w->publish('CREATE TABLE {m1} (id INT NOT NULL PRIMARY KEY); INSERT INTO {m1} VALUES (1)');
    $run = $w->approveApply();
    $step = $w->step($run, 1);

    $worker = StepProcess::start($step, 'before_commit');
    expect(StepProcess::waitForExit($worker))->toBeTrue(StepProcess::describe($worker));

    $step->refresh();

    expect($step->status)->toBe(MigrationStepStatus::Running)
        ->and($step->pg_xid)->toMatch('/^\d+$/')
        ->and($step->statements->pluck('status.value')->all())->toBe(['succeeded', 'succeeded'])
        ->and(waitUntilSessionGone($this->it, $step))->toBeTrue()
        ->and($this->it->tableExists('m1'))->toBeFalse();

    silenceStep($step);

    expect(app(MigrationReaper::class)->reap()['settled'])->toBe(1);

    $step->refresh();
    $target = $w->target->fresh();

    expect($step->status)->toBe(MigrationStepStatus::NotApplied)
        ->and($step->error_message)->toContain('rolled it back')
        ->and($step->statements->pluck('status.value')->unique()->all())->toBe(['rolled_back'])
        ->and($w->ledger())->toBe([])
        ->and($this->it->tableExists('m1'))->toBeFalse()
        ->and($run->fresh()->status)->toBe(MigrationRunStatus::Failed)
        ->and($target->state)->toBe(MigrationTargetState::Locked)
        ->and($target->locked_reason)->toBe(MigrationLockReason::Interrupted);

    expect(AuditLog::where('action', 'migration_run.step_failed')->sole()->metadata)->toMatchArray(['outcome' => 'not_applied', 'proof' => 'pg_xact_status']);
});

test('killed while a statement runs: the reaper ends the backend that is still on it, and nothing was applied', function () {
    $w = $this->world;

    $w->publish('CREATE TABLE {m1} (id INT NOT NULL PRIMARY KEY); '.$this->it->heavyWrite());
    $run = $w->approveApply();
    $step = $w->step($run, 1);

    $worker = StepProcess::start($step);

    try {
        expect(StepProcess::waitUntilStatementRuns($step, $worker))->toBeTrue(StepProcess::describe($worker));
        // Let the heavy statement get going: statement 1 is done, statement 2 is on the server.
        usleep(1_500_000);

        $step->refresh();
        StepProcess::kill($worker);

        silenceStep($step);

        // No wait for the server to notice the closed socket: the reaper must cope with a live backend.
        $result = app(MigrationReaper::class)->reap();
    } finally {
        if ($worker->isRunning()) {
            $worker->stop(1, 9);
        }
    }

    $step->refresh();

    // The statement is either still running (then the reaper ended it) or its session already went: in both
    // cases the transaction is rolled back, and the reaper proves it.
    expect($result['settled'])->toBe(1)
        ->and($step->status)->toBe(MigrationStepStatus::NotApplied)
        ->and($this->it->sessionExists((int) $step->backend_pid, $step->backend_session))->toBeFalse()
        ->and($this->it->tableExists('m1'))->toBeFalse()
        ->and($this->it->sinkCount())->toBe(0)
        ->and($step->statements->pluck('status.value')->all())->toBe(['rolled_back', 'rolled_back'])
        ->and($w->target->fresh()->state)->toBe(MigrationTargetState::Locked);
});

test('a worker that returns after the reaper settled its step writes nothing over it and leaves a late_completion entry', function () {
    $w = $this->world;

    $w->publish('CREATE TABLE {m1} (id INT NOT NULL PRIMARY KEY)');
    $run = $w->approveApply();
    $step = $w->step($run, 1);

    // The moment the worker is about to write `applied`, its lease is out and the reaper gets there first.
    $fired = false;

    DB::beforeExecuting(function (string $query, array $bindings) use (&$fired, $step): void {
        if ($fired || ! str_starts_with($query, 'update "migration_steps"') || ! in_array('applied', $bindings, true)) {
            return;
        }

        $fired = true;

        MigrationStep::query()->whereKey($step->id)->update(['lease_expires_at' => now()->subMinute()]);
        app(MigrationReaper::class)->reap();
    });

    app(MigrationExecutor::class)->execute($step, 'it-worker');

    $step->refresh();

    expect($fired)->toBeTrue()
        // Settled once, by the reaper, from the proof.
        ->and($step->status)->toBe(MigrationStepStatus::Applied)
        ->and(AuditLog::where('action', 'migration_run.step_verified')->count())->toBe(1)
        ->and(AuditLog::where('action', 'migration_run.step_applied')->count())->toBe(0)
        ->and($this->it->tableExists('m1'))->toBeTrue()
        ->and($w->target->fresh()->state)->toBe(MigrationTargetState::Locked);

    $late = AuditLog::where('action', 'migration.late_completion')->sole();

    expect($late->metadata)->toMatchArray(['step_id' => $step->id, 'worker_outcome' => 'applied', 'recorded_outcome' => 'applied', 'actor' => 'system']);
});

test('with the feature off the command leaves an orphaned step alone', function () {
    $w = $this->world;

    $w->publish('CREATE TABLE {m1} (id INT NOT NULL PRIMARY KEY)');
    $run = $w->approveApply();
    $step = $w->step($run, 1);

    $worker = StepProcess::start($step, 'after_commit');
    StepProcess::waitForExit($worker);
    silenceStep($step);

    config(['queryproxy.migrations.enabled' => false]);

    $this->artisan('migrations:reap')->assertSuccessful();

    expect($step->fresh()->status)->toBe(MigrationStepStatus::Committing)
        ->and($w->target->fresh()->state)->toBe(MigrationTargetState::Running);

    config(['queryproxy.migrations.enabled' => true]);

    $this->artisan('migrations:reap')->expectsOutputToContain('Settled 1 step(s)')->assertSuccessful();

    expect($step->fresh()->status)->toBe(MigrationStepStatus::Applied);
});

test('a rollback run killed after COMMIT: the reaper writes applied from pg_xact_status and the migration is pending again', function () {
    $w = $this->world;

    $w->publish('CREATE TABLE {m1} (id INT NOT NULL PRIMARY KEY)', 'DROP TABLE {m1}');
    $w->publish('CREATE TABLE {m2} (id INT NOT NULL PRIMARY KEY)', 'DROP TABLE {m2}');

    // Both applied; the rollback run takes the last one back.
    expect($w->apply()->status)->toBe(MigrationRunStatus::Succeeded)
        ->and($w->ledger())->toBe([1, 2]);

    $run = $w->approveRollback();
    $step = $w->step($run, 2);

    $worker = StepProcess::start($step, 'after_commit');
    expect(StepProcess::waitForExit($worker))->toBeTrue(StepProcess::describe($worker));

    $step->refresh();

    // The DROP committed on the target; the worker died before it wrote anything about it.
    expect($step->status)->toBe(MigrationStepStatus::Committing)
        ->and($this->it->tableExists('m2'))->toBeFalse()
        ->and($w->ledger())->toBe([1, 2])
        ->and(waitUntilSessionGone($this->it, $step))->toBeTrue();

    silenceStep($step);

    expect(app(MigrationReaper::class)->reap()['settled'])->toBe(1);

    $target = $w->target->fresh();

    expect($step->fresh()->status)->toBe(MigrationStepStatus::Applied)
        // The ledger agrees with the target: migration 2 is not applied any more and waits again.
        ->and($w->ledger())->toBe([1])
        ->and($w->pending())->toBe([2])
        ->and($this->it->tableExists('m1'))->toBeTrue()
        ->and($run->fresh()->status)->toBe(MigrationRunStatus::Failed)
        ->and($target->state)->toBe(MigrationTargetState::Locked)
        ->and($target->locked_reason)->toBe(MigrationLockReason::Interrupted)
        ->and(AuditLog::where('action', 'migration_run.step_verified')->sole()->metadata['proof'])->toBe('pg_xact_status');
});

test('a step the reaper fenced never sends COMMIT', function () {
    $w = $this->world;

    $w->publish('CREATE TABLE {m1} (id INT NOT NULL PRIMARY KEY)');
    $run = $w->approveApply();
    $step = $w->step($run, 1);

    // Just before the step is written as committing, its lease runs out (the reaper's fence).
    $fired = false;

    DB::beforeExecuting(function (string $query, array $bindings) use (&$fired, $step): void {
        if ($fired || ! str_starts_with($query, 'update "migration_steps"') || ($bindings[0] ?? null) !== 'committing') {
            return;
        }

        $fired = true;
        MigrationStep::query()->whereKey($step->id)->update(['lease_expires_at' => now()->subMinute()]);
    });

    app(MigrationExecutor::class)->execute($step, 'it-worker');

    expect($fired)->toBeTrue()
        ->and($step->fresh()->status)->toBe(MigrationStepStatus::Running)
        // Closing the session rolled the open transaction back: nothing reached the target for good.
        ->and($this->it->tableExists('m1'))->toBeFalse()
        ->and($w->target->fresh()->state)->toBe(MigrationTargetState::Running);
});

test('a step whose lease the reaper cut does not get it back between two statements', function () {
    $w = $this->world;

    $w->publish('INSERT INTO {sink} VALUES (1); INSERT INTO {sink} VALUES (2)');
    $run = $w->approveApply();
    $step = $w->step($run, 1);

    $fired = false;

    DB::beforeExecuting(function (string $query, array $bindings) use (&$fired, $step): void {
        if ($fired || ! str_starts_with($query, 'update "migration_steps" set "heartbeat_at" = ?, "lease_expires_at" = ?')) {
            return;
        }

        $fired = true;
        MigrationStep::query()->whereKey($step->id)->update(['lease_expires_at' => now()->subMinute()]);
    });

    app(MigrationExecutor::class)->execute($step, 'it-worker');

    $step->refresh();

    // Statement 1 ran; renewing the lease found it cut and the worker stopped: statement 2 never started.
    expect($fired)->toBeTrue()
        ->and($step->status)->toBe(MigrationStepStatus::Running)
        ->and($step->statements->pluck('ordinal')->all())->toBe([1])
        ->and($this->it->sinkCount())->toBe(0);
});

test('a first job lost before its claim: the reaper hands the run out again and every statement runs once', function (string $how) {
    $w = $this->world;

    $w->publish('CREATE TABLE {m1} (id INT NOT NULL PRIMARY KEY); INSERT INTO {sink} VALUES (1)');
    $w->publish('INSERT INTO {sink} VALUES (2)');
    $run = $w->approveApply();
    $step = $w->step($run, 1);

    $w->loseQueuedJob($how);

    expect($run->fresh()->status)->toBe(MigrationRunStatus::Queued)
        ->and($step->fresh()->status)->toBe(MigrationStepStatus::Pending)
        ->and($w->waitingJobs())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe($how === 'refused_claim' ? 1 : 0);

    $w->ageApproval($run);

    expect(app(MigrationReaper::class)->reap())->toBe(['settled' => 0, 'deferred' => 0, 'redispatched' => 1]);

    $w->workQueue();

    expect($run->fresh()->status)->toBe(MigrationRunStatus::Succeeded)
        ->and($w->ledger())->toBe([1, 2])
        ->and($this->it->sinkCount())->toBe(2)
        ->and($w->target->fresh()->state)->toBe(MigrationTargetState::Ready);

    // The reservation of the killed worker runs out: the queue fails that job, and nothing is touched.
    $this->travel(2)->hours();
    $w->workOnce();

    expect(DB::table('jobs')->count())->toBe(0)
        ->and($run->fresh()->status)->toBe(MigrationRunStatus::Succeeded)
        ->and($this->it->sinkCount())->toBe(2);
})->with(['refused_claim', 'killed_worker']);

test('a second job for a run that only waited its turn changes nothing: every statement runs once', function () {
    $w = $this->world;

    $w->publish('INSERT INTO {sink} VALUES (1)');
    $run = $w->approveApply();
    $w->ageApproval($run);

    // The first job is still on the queue, and the reaper cannot tell.
    expect(app(MigrationReaper::class)->reap()['redispatched'])->toBe(1)
        ->and($w->waitingJobs())->toBe(2);

    $w->workQueue();

    expect($run->fresh()->status)->toBe(MigrationRunStatus::Succeeded)
        ->and($w->step($run, 1)->statements)->toHaveCount(1)
        ->and($this->it->sinkCount())->toBe(1)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

test('a stranded run that was asked to stop ends stopped and leaves the target ready', function () {
    $w = $this->world;

    $w->publish('INSERT INTO {sink} VALUES (1)');
    $run = $w->approveApply();
    $w->loseQueuedJob('refused_claim');
    $w->ageApproval($run);

    app(MigrationStopService::class)->request($run->fresh(), $w->dba, MigrationStopMode::AfterStatement);

    expect(app(MigrationReaper::class)->reap()['redispatched'])->toBe(1);

    $w->workQueue();

    expect($run->fresh()->status)->toBe(MigrationRunStatus::Stopped)
        ->and($w->step($run, 1)->status)->toBe(MigrationStepStatus::NotApplied)
        ->and($this->it->sinkCount())->toBe(0)
        ->and($w->target->fresh()->state)->toBe(MigrationTargetState::Ready)
        ->and($w->target->fresh()->active_run_id)->toBeNull();
});
