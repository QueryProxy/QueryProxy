<?php

/*
 * A real PostgreSQL, MySQL or MariaDB target that stops answering in the middle
 * of a migration (ADR-031, Faz 28). The frozen connection goes through
 * tests/Support/silent_target.php in proxy mode, which stops relaying right
 * after it passed the chosen message on; the worker is the real `queue:work`.
 * "The server answers again" is the connection pointed back at it.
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
use App\Models\MigrationStatementExecution;
use App\Models\MigrationStep;
use App\Services\Migrations\MigrationReaper;
use App\Services\Migrations\MigrationStopService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Integration\IntegrationTarget;
use Tests\Integration\Migrations\MigrationItWorld;
use Tests\Integration\Migrations\StepProcess;

beforeEach(function () {
    // Set first: afterEach reads them also when the test is skipped.
    $this->proxy = $this->worker = null;

    if (! IntegrationTarget::configured()) {
        IntegrationTarget::failIfRequired('the server is not configured.');
        $this->markTestSkipped(IntegrationTarget::SKIP_MESSAGE);
    }

    if (IntegrationTarget::flavor() !== '' || ! in_array(IntegrationTarget::driver(), [DbDriver::Pgsql, DbDriver::Mysql, DbDriver::Mariadb], true)) {
        $this->markTestSkipped('PostgreSQL, MySQL and MariaDB only.');
    }

    Notification::fake();
    config(['queryproxy.migrations.enabled' => true]);

    $this->it = IntegrationTarget::start();
    $this->frozen = MigrationItWorld::make($this->it);
    $this->healthy = MigrationItWorld::make($this->it);
});

afterEach(function () {
    $this->worker?->stop(0);
    // Closing the stand-in closes its sessions on the server, so the fixtures can be dropped.
    $this->proxy?->stop(0);

    if (isset($this->it)) {
        $this->it->stop();
    }
});

/**
 * @return array<string, array{0: string|null, 1: string, 2: string, 3: MigrationStepStatus, 4: int}>
 *                                                                                                    driver ("pgsql", "mysql" for both of its family), script, the message after which the target is silent,
 *                                                                                                    what the reaper can prove once it answers again, rows the script left in the sink
 */
dataset('freezes', [
    'PostgreSQL, while a statement is awaited' => ['pgsql', 'INSERT INTO {sink} VALUES (41)', 'VALUES (41)', MigrationStepStatus::NotApplied, 0],
    'PostgreSQL, while the COMMIT is awaited' => ['pgsql', 'INSERT INTO {sink} VALUES (41)', 'COMMIT', MigrationStepStatus::Applied, 1],
    'PostgreSQL, while the ROLLBACK is awaited' => ['pgsql', 'INSERT INTO {sink} VALUES (41); SELECT 1 / 0', 'ROLLBACK', MigrationStepStatus::NotApplied, 0],
    // MySQL and MariaDB commit statement by statement: what became of the one in flight cannot be proved.
    'MySQL or MariaDB, while a statement is awaited' => ['mysql', 'INSERT INTO {sink} VALUES (1); INSERT INTO {sink} VALUES (41)', 'VALUES (41)', MigrationStepStatus::Unknown, 1],
]);

test('a target that freezes mid-migration costs one worker a few seconds past the timeout; other targets go on and nothing is made up', function (string $family, string $script, string $marker, MigrationStepStatus $proved, int $rows) {
    $onPostgres = IntegrationTarget::driver() === DbDriver::Pgsql;

    if ($onPostgres !== ($family === 'pgsql')) {
        $this->markTestSkipped("The {$family} freeze points only.");
    }

    $frozen = $this->frozen;
    $healthy = $this->healthy;

    $frozen->publish($script)->forceFill(['timeout_seconds' => 4])->save();
    // Longer than the frozen step's limit and grace together, well inside its own: it is not cut.
    $healthy->publish('CREATE TABLE {m2} (id INT NOT NULL PRIMARY KEY); SELECT '.($onPostgres ? 'pg_sleep(11)' : 'SLEEP(11)'))
        ->forceFill(['timeout_seconds' => 30])->save();

    $frozenRun = $frozen->approveApply();
    $healthyRun = $healthy->approveApply();
    $step = $frozen->step($frozenRun, 1);

    [$this->proxy, $port] = StepProcess::silentTarget('proxy', IntegrationTarget::env('HOST'), IntegrationTarget::env('PORT'), $marker);
    // No TLS: the stand-in has to read the messages.
    $frozen->connection->forceFill(['host' => '127.0.0.1', 'port' => (string) $port, 'options' => []])->save();

    DB::table('jobs')->delete();
    StepProcess::enqueue($step);
    StepProcess::enqueue($healthy->step($healthyRun, 1));

    $database = (string) config('database.connections.it_app.database');
    $startedAt = microtime(true);
    $this->worker = StepProcess::worker($database);

    expect(StepProcess::signalThatEnded($this->worker))->toBe(SIGALRM, StepProcess::describe($this->worker))
        ->and(microtime(true) - $startedAt)->toBeGreaterThan(8.5)->toBeLessThan(25.0);

    $waiting = $marker === 'COMMIT' ? MigrationStepStatus::Committing : MigrationStepStatus::Running;
    $statements = fn (): array => MigrationStatementExecution::query()->where('step_id', $step->id)->orderBy('ordinal')->pluck('status')->map->value->all();
    $recorded = $statements();

    expect($step->fresh()->status)->toBe($waiting)
        ->and($recorded)->not->toBeEmpty()
        ->and($frozenRun->fresh()->status)->toBe(MigrationRunStatus::Running)
        ->and($frozen->target->fresh()->state)->toBe(MigrationTargetState::Running);

    // The supervisor's next worker: the killed job stays reserved, the other target's run goes through.
    $this->worker = StepProcess::worker($database);

    expect(StepProcess::signalThatEnded($this->worker))->toBeNull(StepProcess::describe($this->worker))
        ->and($healthy->step($healthyRun, 1)->status)->toBe(MigrationStepStatus::Applied, StepProcess::describe($this->worker))
        ->and($healthyRun->fresh()->status)->toBe(MigrationRunStatus::Succeeded)
        ->and($step->fresh()->status)->toBe($waiting)
        ->and($statements())->toBe($recorded);

    // A kill goes to the same frozen target: it returns, keeps the request and says the signal did not arrive.
    if ($marker === 'VALUES (41)') {
        $startedAt = microtime(true);
        $result = app(MigrationStopService::class)->request($frozenRun->fresh(), $frozen->dba, MigrationStopMode::Kill);

        expect(microtime(true) - $startedAt)->toBeLessThan(15.0)
            ->and($result->signalled)->toBeFalse()
            ->and($frozenRun->fresh()->stop_mode)->toBe(MigrationStopMode::Kill);
    }

    // The server answers again and the lease has run out: the reaper settles from what can be proved.
    $this->proxy->stop(0);
    $frozen->connection->forceFill(['host' => IntegrationTarget::env('HOST'), 'port' => IntegrationTarget::env('PORT'), 'options' => ['tls' => IntegrationTarget::functionalTls()]])->save();
    MigrationStep::query()->whereKey($step->id)->update(['lease_expires_at' => now()->subMinute()]);

    $settled = 0;

    // A transaction the server has not yet given up on is looked at again.
    for ($pass = 0; $pass < 20 && $settled === 0; $pass++) {
        usleep(200_000);
        $settled = app(MigrationReaper::class)->reap()['settled'];
    }

    $expected = match ($proved) {
        MigrationStepStatus::Applied => [MigrationStatementStatus::Succeeded->value],
        MigrationStepStatus::Unknown => [MigrationStatementStatus::Succeeded->value, MigrationStatementStatus::Unknown->value],
        // The transaction was rolled back, so every recorded statement was.
        default => array_fill(0, count($recorded), MigrationStatementStatus::RolledBack->value),
    };

    expect($settled)->toBe(1)
        ->and($step->fresh()->status)->toBe($proved)
        ->and($statements())->toBe($expected)
        ->and($frozen->target->fresh()->state)->toBe(MigrationTargetState::Locked)
        ->and($frozen->target->fresh()->locked_reason)->toBe($proved === MigrationStepStatus::Unknown ? MigrationLockReason::Unknown : MigrationLockReason::Interrupted)
        // Sent once or not at all.
        ->and((int) $this->it->admin()->scalar($this->it->sql('SELECT COUNT(*) FROM {sink}')))->toBe($rows);
})->with('freezes');

test('a renewed lease of the step and its slot ends where the first one did, not a timeout after the last statement', function () {
    $sleep = IntegrationTarget::driver() === DbDriver::Pgsql ? 'pg_sleep' : 'SLEEP';

    // The lease of a 60 second step is 90 seconds; counted again from the first statement it would be 96.
    $this->frozen->publish("SELECT {$sleep}(6); SELECT {$sleep}(5)")->forceFill(['timeout_seconds' => 60])->save();
    $step = $this->frozen->step($this->frozen->approveApply(), 1);

    $this->worker = StepProcess::start($step);

    $second = fn (): bool => MigrationStatementExecution::query()->where('step_id', $step->id)->where('ordinal', 2)->exists();

    for ($deadline = microtime(true) + 30; ! $second() && $this->worker->isRunning() && microtime(true) < $deadline;) {
        usleep(100_000);
    }

    expect($second())->toBeTrue(StepProcess::describe($this->worker));

    $step = $step->fresh();
    $slot = DB::table('connection_migration_slots')->where('step_id', $step->id)->value('lease_expires_at');

    expect($step->heartbeat_at->getTimestamp() - $step->started_at->getTimestamp())->toBeGreaterThanOrEqual(5)
        ->and($step->lease_expires_at->getTimestamp() - $step->started_at->getTimestamp())->toBeLessThanOrEqual(91)
        ->and(Carbon::parse($slot)->getTimestamp() - $step->started_at->getTimestamp())->toBeLessThanOrEqual(91)
        ->and(StepProcess::waitForExit($this->worker, 30))->toBeTrue(StepProcess::describe($this->worker))
        ->and($step->fresh()->status)->toBe(MigrationStepStatus::Applied);
});
