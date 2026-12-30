<?php

/*
 * The migration reaper on a real MySQL or MariaDB target (ADR-031, Faz 08). The
 * worker is a child process running the real MigrationExecutor (step_process.php)
 * that is killed with SIGKILL while a statement runs. DDL and DML are not part of
 * any transaction here, so the target can say nothing about what became of the
 * statement: the step is `unknown`, the target stays locked and nothing is run a
 * second time.
 *
 * Group "integration"; skipped without QUERYPROXY_IT_* or on another driver.
 */

use App\Enums\MigrationLockReason;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStatementStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationStopMode;
use App\Enums\MigrationTargetState;
use App\Enums\MigrationTxMode;
use App\Models\AuditLog;
use App\Models\MigrationStatementExecution;
use App\Models\MigrationStep;
use App\Services\Migrations\ConnectionMigrationSlot;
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

    if (! IntegrationTarget::isMysqlFamily()) {
        $this->markTestSkipped('MySQL and MariaDB only.');
    }

    Notification::fake();
    config(['queryproxy.migrations.enabled' => true]);

    $this->it = IntegrationTarget::start(nums: true);
    $this->world = MigrationItWorld::make($this->it);
});

afterEach(function () {
    if (isset($this->it)) {
        // A statement still running on the target would hold the tables the fixtures drop.
        foreach (MigrationStep::query()->whereNotNull('backend_pid')->pluck('backend_pid') as $pid) {
            try {
                $this->it->admin()->unprepared('KILL '.(int) $pid);
            } catch (Throwable) {
                // Already gone.
            }
        }

        $this->it->stop();
    }
});

/** Start the worker on the first step and kill it while statement 2 (a long INSERT ... SELECT) runs. */
function killWorkerMidStatement(object $test): MigrationStep
{
    $w = $test->world;

    $w->publish('INSERT INTO {sink} VALUES (1); '.$test->it->heavyWrite());
    $w->publish('CREATE TABLE {m2} (id INT NOT NULL PRIMARY KEY)');

    $run = $w->approveApply();
    $step = $w->step($run, 1);
    $worker = StepProcess::start($step);

    try {
        // Statement 1 done, statement 2 recorded and on the server.
        $deadline = microtime(true) + 30;

        do {
            usleep(100_000);
            $second = MigrationStatementExecution::query()->where('step_id', $step->id)->where('ordinal', 2)->exists();
        } while (! $second && $worker->isRunning() && microtime(true) < $deadline);

        expect($second)->toBeTrue(StepProcess::describe($worker));

        // Let it get going on the server.
        usleep(1_500_000);

        StepProcess::kill($worker);
    } finally {
        if ($worker->isRunning()) {
            $worker->stop(1, 9);
        }
    }

    $step->refresh();

    // Time passes: heartbeat silent, lease out.
    MigrationStep::query()->whereKey($step->id)->update(['heartbeat_at' => now()->subMinutes(5), 'lease_expires_at' => now()->subMinute()]);

    return $step->refresh();
}

test('a worker killed while a statement runs: the step is unknown, the target locked, and no statement runs again', function () {
    $w = $this->world;

    $step = killWorkerMidStatement($this);
    $run = $step->run;

    expect($step->status)->toBe(MigrationStepStatus::Running)
        ->and($step->tx_mode)->toBe(MigrationTxMode::PerStatement)
        ->and($step->backend_pid)->toBeGreaterThan(0)
        ->and($w->target->fresh()->state)->toBe(MigrationTargetState::Running);

    $result = app(MigrationReaper::class)->reap();

    $step->refresh();
    $target = $w->target->fresh();

    expect($result['settled'])->toBe(1)
        ->and($step->status)->toBe(MigrationStepStatus::Unknown)
        ->and($step->error_message)->toContain('statement 2')
        // The first statement is on the target and stays recorded; the second is not known either way.
        ->and($step->statements->pluck('status.value')->all())->toBe(['succeeded', 'unknown'])
        ->and($run->fresh()->status)->toBe(MigrationRunStatus::Failed)
        ->and($target->state)->toBe(MigrationTargetState::Locked)
        ->and($target->locked_reason)->toBe(MigrationLockReason::Unknown)
        ->and($target->locked_step_id)->toBe($step->id)
        ->and($w->ledger())->toBe([])
        ->and($w->pending())->toBe([1, 2]);

    $unknown = AuditLog::where('action', 'migration_run.step_unknown')->sole()->metadata;

    expect($unknown)->toMatchArray(['step_id' => $step->id, 'statement' => 2, 'applied_statements' => 1, 'settled_by' => 'reaper']);

    // The reaper's KILL QUERY ended the long statement: nothing of it is left running.
    $session = (int) $step->backend_pid;

    expect($this->it->waitUntilStatementGone($session, null, 15))->toBeTrue();

    $sinkAfterReap = $this->it->sinkCount();

    // Nothing runs a statement a second time: not another delivery, not another pass, not the rest of the run.
    expect(app(MigrationExecutor::class)->execute($step->fresh(), 'late-worker'))->toBeTrue();
    app(MigrationReaper::class)->reap();
    $w->drain($run->fresh());

    expect($step->statements()->count())->toBe(2)
        ->and($this->it->sinkCount())->toBe($sinkAfterReap)
        // Statement 1 inserted its row once; the killed INSERT ... SELECT stored nothing (it is atomic).
        ->and($sinkAfterReap)->toBe(1)
        ->and($this->it->tableExists('m2'))->toBeFalse()
        ->and($w->step($run, 2)->status)->toBe(MigrationStepStatus::Pending)
        ->and($step->fresh()->status)->toBe(MigrationStepStatus::Unknown)
        ->and($w->target->fresh()->state)->toBe(MigrationTargetState::Locked);
});

test('a step whose session ended with the worker and whose heartbeat is silent is settled before its lease is out', function () {
    $w = $this->world;

    $w->publish('INSERT INTO {sink} VALUES (1); INSERT INTO {sink} VALUES (2)');
    $run = $w->approveApply();
    $step = $w->step($run, 1);

    // The worker claimed the step and started statement 2, then everything about it vanished: the session
    // id it recorded is one that no longer exists on the server.
    $w->target->forceFill(['state' => MigrationTargetState::Running])->save();
    $run->forceFill(['status' => MigrationRunStatus::Running])->save();

    $session = $this->it->session('probe');
    $gone = (int) $session->selectOne('SELECT CONNECTION_ID() AS id')->id;
    DB::purge('it_admin_probe');

    MigrationStep::query()->whereKey($step->id)->update([
        'status' => MigrationStepStatus::Running->value,
        'worker_id' => 'dead-worker',
        'backend_pid' => $gone,
        'heartbeat_at' => now()->subMinutes(5),
        'lease_expires_at' => now()->addMinutes(20),
    ]);

    $statement = new MigrationStatementExecution;
    $statement->forceFill(['step_id' => $step->id, 'ordinal' => 1, 'status' => MigrationStatementStatus::Succeeded, 'started_at' => now()->subMinutes(6)])->save();

    app(ConnectionMigrationSlot::class)->acquire($w->connection->id, $step->id, 600);

    // The probe session may linger for a moment on the server.
    $deadline = microtime(true) + 10;

    while ($this->it->sessionExists($gone) && microtime(true) < $deadline) {
        usleep(100_000);
    }

    expect(app(MigrationReaper::class)->reap()['settled'])->toBe(1)
        ->and($step->fresh()->status)->toBe(MigrationStepStatus::Partial)
        ->and($run->fresh()->status)->toBe(MigrationRunStatus::Failed)
        ->and($w->target->fresh()->state)->toBe(MigrationTargetState::Locked)
        ->and(app(ConnectionMigrationSlot::class)->holder($w->connection->id))->toBeNull();
});

test('with the feature off the command leaves an orphaned step alone', function () {
    $step = killWorkerMidStatement($this);

    config(['queryproxy.migrations.enabled' => false]);

    $this->artisan('migrations:reap')->assertSuccessful();

    expect($step->fresh()->status)->toBe(MigrationStepStatus::Running)
        ->and($this->world->target->fresh()->state)->toBe(MigrationTargetState::Running)
        ->and(AuditLog::where('action', 'like', 'migration_run.step_%')->count())->toBe(0);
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
