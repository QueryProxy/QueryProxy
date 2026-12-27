<?php

use App\Enums\DbDriver;
use App\Enums\MigrationLockReason;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStatementStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationStopMode;
use App\Enums\MigrationTargetState;
use App\Models\AuditLog;
use App\Models\MigrationRun;
use App\Models\MigrationStatementExecution;
use App\Models\MigrationStep;
use App\Services\Approvals\MigrationRunApprovalService;
use App\Services\Migrations\MigrationChecksum;
use App\Services\Migrations\MigrationReaper;
use App\Services\Migrations\MigrationRunService;
use App\Services\Migrations\MigrationStopService;
use App\Services\Sql\SqlInspector;
use App\Support\ProcessDeadline;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Integration\Migrations\StepProcess;
use Tests\Support\MigrationRunWorld;

/*
 * A target that accepts and then says nothing (tests/Support/silent_target.php)
 * against the real `migrations` worker and the real stop request. The same on a
 * real server that stops answering mid-migration is in
 * tests/Integration/Migrations/FrozenTargetTest.php.
 */

beforeEach(function () {
    // Set first: afterEach reads them also when the test is skipped.
    $this->silent = $this->worker = $this->database = null;

    if (! function_exists('pcntl_alarm')) {
        $this->markTestSkipped('The deadline of a worker needs pcntl.');
    }

    Notification::fake();
    config(['queryproxy.migrations.enabled' => true]);

    // An application database a child process can open.
    $this->database = (string) tempnam(sys_get_temp_dir(), 'qp_frozen_');
    $this->originalDefault = DB::getDefaultConnection();

    config(['database.connections.frozen_app' => ['database' => $this->database] + config('database.connections.sqlite')]);
    DB::setDefaultConnection('frozen_app');
    Artisan::call('migrate', ['--database' => 'frozen_app', '--force' => true]);
});

afterEach(function () {
    if ($this->database === null) {
        return;
    }

    $this->silent?->stop(0);
    $this->worker?->stop(0);
    DB::setDefaultConnection($this->originalDefault);
    DB::purge('frozen_app');
    @unlink($this->database);
});

/**
 * An approved run of one migration, its step waiting; the job is not dispatched.
 * (The world's factory freezes a checksum without the down script it sets
 * afterwards; the executor compares against the real one.)
 *
 * @return array{0: MigrationRunWorld, 1: MigrationRun, 2: MigrationStep}
 */
function waitingRun(int $timeout = 60, DbDriver $driver = DbDriver::Pgsql): array
{
    $world = MigrationRunWorld::make(1);
    $world->connection->forceFill(['driver' => $driver])->save();
    $migration = $world->migrations[1];
    $migration->forceFill([
        'checksum' => MigrationChecksum::ofMigration($migration),
        'tx_mode' => app(SqlInspector::class)->inspectMigration($migration->up_sql, $driver)->txMode,
        'timeout_seconds' => $timeout,
    ])->save();

    $run = app(MigrationRunService::class)->requestApply($world->target, $world->writer);
    app(MigrationRunApprovalService::class)->approve($run, $world->dba);

    return [$world, $run->refresh(), $run->steps()->sole()];
}

/**
 * A run waiting for its first step, on a target that is the silent stand-in.
 *
 * @return array{0: MigrationRunWorld, 1: MigrationStep}
 */
function frozenRun(object $test, string $driver): array
{
    [$test->silent, $port] = StepProcess::silentTarget($driver);

    [$world, , $step] = waitingRun(timeout: 2, driver: DbDriver::from($driver));
    // No TLS settings: the stand-in speaks none, and it is the silence that is under test.
    $world->connection->forceFill(['host' => '127.0.0.1', 'port' => (string) $port, 'options' => []])->save();

    return [$world, $step];
}

test('a step on a target that never answers ends with its worker shortly after its timeout, and the next job is taken', function (string $driver) {
    [$world, $step] = frozenRun($this, $driver);

    // Behind it on the queue: a step of another target that needs no answer from anywhere (its run is asked to stop).
    [, $otherRun, $otherStep] = waitingRun();
    $otherRun->forceFill(['stop_requested_at' => now(), 'stop_mode' => MigrationStopMode::AfterStatement])->save();

    StepProcess::enqueue($step);
    StepProcess::enqueue($otherStep);

    $startedAt = microtime(true);
    $this->worker = StepProcess::worker($this->database);

    expect(StepProcess::signalThatEnded($this->worker))->toBe(SIGALRM, StepProcess::describe($this->worker))
        // Its timeout (2) and the grace (5), and not much more.
        ->and(microtime(true) - $startedAt)->toBeGreaterThan(6.5)->toBeLessThan(20.0)
        // Nothing is concluded by the process that was lost.
        ->and($step->fresh()->status)->toBe(MigrationStepStatus::Running)
        ->and($step->fresh()->statements)->toBeEmpty()
        ->and($world->target->fresh()->state)->toBe(MigrationTargetState::Running);

    $this->worker = StepProcess::worker($this->database);

    expect(StepProcess::signalThatEnded($this->worker))->toBeNull(StepProcess::describe($this->worker))
        ->and($otherStep->fresh()->status)->toBe(MigrationStepStatus::NotApplied);

    // The lease runs out and the reaper settles it from the records: no statement was ever recorded, so none was sent.
    MigrationStep::query()->whereKey($step->id)->update(['lease_expires_at' => now()->subMinute()]);

    expect(app(MigrationReaper::class)->reap()['settled'])->toBe(1)
        ->and($step->fresh()->status)->toBe(MigrationStepStatus::NotApplied)
        ->and($world->target->fresh()->state)->toBe(MigrationTargetState::Locked)
        ->and($world->target->fresh()->locked_reason)->toBe(MigrationLockReason::Interrupted);
})->with(['pgsql', 'mysql']);

test('a kill stop on a target that does not answer returns, keeps the request and says the signal did not arrive', function (string $driver) {
    [$world, $step] = frozenRun($this, $driver);

    $run = $step->run;
    $run->forceFill(['status' => MigrationRunStatus::Running, 'started_at' => now()])->save();
    $world->target->forceFill(['state' => MigrationTargetState::Running])->save();
    $step->forceFill(['status' => MigrationStepStatus::Running, 'backend_pid' => 4242, 'worker_id' => 'w', 'heartbeat_at' => now(), 'lease_expires_at' => now()->addMinutes(10)])->save();
    (new MigrationStatementExecution)->forceFill(['step_id' => $step->id, 'ordinal' => 1, 'status' => MigrationStatementStatus::Started, 'started_at' => now()])->save();

    $startedAt = microtime(true);
    $result = app(MigrationStopService::class)->request($run->refresh(), $world->dba, MigrationStopMode::Kill);

    expect(microtime(true) - $startedAt)->toBeLessThan(15.0)
        ->and($result->signalled)->toBeFalse()
        ->and($result->signalFailed())->toBeTrue()
        ->and($run->fresh()->stop_mode)->toBe(MigrationStopMode::Kill)
        ->and($run->fresh()->stop_requested_by)->toBe($world->dba->id)
        ->and(AuditLog::where('action', 'migration_run.stop_signalled')->sole()->metadata['signalled'])->toBeFalse();
})->with(['pgsql', 'mysql']);

test('a job delivered again gives up on a target that does not answer, and the queue drops it', function (string $driver) {
    [$world, $step] = frozenRun($this, $driver);

    // As a lost worker leaves it: the step open on the target with a statement under way, the lease out.
    $step->run->forceFill(['status' => MigrationRunStatus::Running, 'started_at' => now()])->save();
    $world->target->forceFill(['state' => MigrationTargetState::Running])->save();
    $step->forceFill(['status' => MigrationStepStatus::Running, 'backend_pid' => 4242, 'pg_xid' => $driver === 'pgsql' ? '1234' : null, 'worker_id' => 'gone', 'heartbeat_at' => now()->subMinutes(5), 'lease_expires_at' => now()->subMinute()])->save();
    (new MigrationStatementExecution)->forceFill(['step_id' => $step->id, 'ordinal' => 1, 'status' => MigrationStatementStatus::Started, 'started_at' => now()])->save();

    // Its job, with its one attempt spent: what the queue hands out after `retry_after`.
    StepProcess::enqueue($step);
    DB::table('jobs')->update(['attempts' => 1]);

    $startedAt = microtime(true);
    $this->worker = StepProcess::worker($this->database, timeout: 30, failureDeadline: 2);

    expect(StepProcess::signalThatEnded($this->worker))->toBe(SIGALRM, StepProcess::describe($this->worker))
        ->and(microtime(true) - $startedAt)->toBeLessThan(15.0)
        // Dropped before failed() ran, so the next worker does not get it again.
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and($step->fresh()->status)->toBe(MigrationStepStatus::Running)
        ->and($world->target->fresh()->state)->toBe(MigrationTargetState::Running);
})->with(['pgsql', 'mysql']);

test('a deadline gives back the handler and what was left of the alarm it interrupted', function () {
    $previous = pcntl_signal_get_handler(SIGALRM);
    $handler = fn () => null;

    try {
        pcntl_signal(SIGALRM, $handler);
        pcntl_alarm(100);

        expect(ProcessDeadline::run(30, fn (): array => [pcntl_signal_get_handler(SIGALRM), 'done']))->toBe([SIG_DFL, 'done'])
            ->and(pcntl_signal_get_handler(SIGALRM))->toBe($handler)
            ->and(pcntl_alarm(0))->toBeGreaterThan(90)->toBeLessThanOrEqual(100);

        // On PID 1 a default action is never delivered: the handler that was there keeps its job.
        expect(ProcessDeadline::run(30, fn () => pcntl_signal_get_handler(SIGALRM), processId: 1))->toBe($handler);

        // Also when the work throws, and with no alarm before there is none after.
        expect(fn () => ProcessDeadline::run(30, fn () => throw new RuntimeException('boom')))->toThrow(RuntimeException::class)
            ->and(pcntl_signal_get_handler(SIGALRM))->toBe($handler)
            ->and(pcntl_alarm(0))->toBe(0);
    } finally {
        pcntl_alarm(0);
        pcntl_signal(SIGALRM, $previous);
    }
});
