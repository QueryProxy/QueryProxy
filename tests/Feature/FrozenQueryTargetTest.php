<?php

use App\Enums\DbDriver;
use App\Enums\QueryRequestStatus;
use App\Enums\StatementType;
use App\Jobs\ExecuteQueryRequest;
use App\Models\AuditLog;
use App\Models\Connection;
use App\Models\QueryRequest;
use App\Models\Team;
use App\Services\Audit\AuditRecorder;
use App\Services\Execution\QueryExecutor;
use App\Support\ProcessDeadline;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

/*
 * A target that accepts and then says nothing (tests/Support/silent_target.php)
 * against the real query worker. The same on a real server that stops answering
 * mid-run is in tests/Integration/FrozenQueryTargetTest.php.
 */

beforeEach(function () {
    // Set first: afterEach reads them also when a test needs none.
    $this->silent = $this->worker = $this->database = $this->target = null;

    Notification::fake();
});

afterEach(function () {
    $this->silent?->stop(0);
    $this->worker?->stop(0);

    if ($this->database !== null) {
        DB::setDefaultConnection($this->originalDefault);
        DB::purge('frozen_app');
        @unlink($this->database);
    }

    if ($this->target !== null) {
        @unlink($this->target);
    }
});

/** Make the application database a file a child process can open. */
function frozenAppDatabase(object $test): void
{
    $test->database = (string) tempnam(sys_get_temp_dir(), 'qp_frozen_');
    $test->originalDefault = DB::getDefaultConnection();

    config(['database.connections.frozen_app' => ['database' => $test->database] + config('database.connections.sqlite')]);
    DB::setDefaultConnection('frozen_app');
    Artisan::call('migrate', ['--database' => 'frozen_app', '--force' => true]);
}

function frozenQueued(Connection $connection, string $sql, StatementType $type): QueryRequest
{
    $request = QueryRequest::factory()->create([
        'team_id' => $connection->team_id,
        'connection_id' => $connection->id,
        'type' => $type,
        'sql_original' => $sql,
        'sql_prepared' => $sql,
        'status' => QueryRequestStatus::Queued,
    ]);

    // Without the name of this test's own database connection, which the worker does not know.
    ExecuteQueryRequest::dispatch($request->fresh()->setConnection(null))->onConnection('database');

    return $request;
}

/**
 * A `queries` worker that exits after one job, started the way supervisord
 * starts it. $artisan stands for `php artisan` where a test has to get into the
 * worker.
 *
 * @param  list<string>  $artisan
 */
function frozenWorker(string $database, int $executionTimeout, array $artisan = []): Process
{
    $artisan = $artisan === [] ? [PHP_BINARY, base_path('artisan')] : $artisan;
    $process = new Process([...$artisan, 'queue:work', 'database', '--queue=queries', '--tries=1', '--timeout='.($executionTimeout + 10), '--max-jobs=1', '--stop-when-empty'], base_path(), [
        'APP_ENV' => 'testing',
        'APP_KEY' => (string) config('app.key'),
        // Never a cached configuration: it could name the developer's database.
        'APP_CONFIG_CACHE' => $database.'.no-config-cache.php',
        'DB_CONNECTION' => 'sqlite',
        'DB_DATABASE' => $database,
        'DB_URL' => '',
        // false removes what the test's own environment may have set.
        'DB_QUEUE_CONNECTION' => false,
        'DB_QUEUE_RETRY_AFTER' => false,
        'QUEUE_CONNECTION' => 'database',
        'CACHE_STORE' => 'database',
        'MAIL_MAILER' => 'array',
        'LOG_CHANNEL' => 'stderr',
        'QUERYPROXY_EXECUTION_TIMEOUT' => (string) $executionTimeout,
    ]);

    $process->setTimeout(60)->start();

    return $process;
}

/** The signal that ended the worker, or null when it exited by itself. */
function frozenWorkerSignal(Process $worker): ?int
{
    try {
        $worker->wait();
    } catch (ProcessSignaledException) {
        // What a deadline does.
    }

    return $worker->hasBeenSignaled() ? $worker->getTermSignal() : null;
}

test('a run on a target that never answers ends its worker shortly after the timeout, and the next request completes', function (string $driver, StatementType $type) {
    if (! function_exists('pcntl_fork')) {
        $this->markTestSkipped('The time limit of a run needs pcntl.');
    }

    frozenAppDatabase($this);
    config(['queryproxy.execution_timeout' => 2]);

    $this->silent = new Process([PHP_BINARY, base_path('tests/Support/silent_target.php'), $driver]);
    $this->silent->start();
    $this->silent->waitUntil(fn (string $stream, string $output) => str_contains($output, "\n"));

    $this->target = (string) tempnam(sys_get_temp_dir(), 'qp_target_');
    (new PDO('sqlite:'.$this->target))->exec('CREATE TABLE notes (id INTEGER)');

    $team = Team::factory()->create();
    // No TLS settings: the stand-in speaks none, and it is the silence that is under test.
    $silent = Connection::factory()->create([
        'team_id' => $team->id,
        'driver' => DbDriver::from($driver),
        'host' => '127.0.0.1',
        'port' => (string) (int) $this->silent->getOutput(),
    ]);
    // Saved afterwards: a new connection is given the default TLS settings.
    $silent->forceFill(['options' => []])->save();
    $healthy = Connection::factory()->sqlite($this->target)->create(['team_id' => $team->id]);

    $sql = $type === StatementType::Read ? 'SELECT 1 LIMIT 1' : 'INSERT INTO notes (id) VALUES (1)';
    $frozen = frozenQueued($silent, $sql, $type);
    $next = frozenQueued($healthy, 'INSERT INTO notes (id) VALUES (2)', StatementType::Write);

    $startedAt = microtime(true);
    $this->worker = frozenWorker($this->database, 2);

    expect(frozenWorkerSignal($this->worker))->toBe(SIGKILL, $this->worker->getErrorOutput())
        // Its timeout (2) and the grace (5), and not much more.
        ->and(microtime(true) - $startedAt)->toBeGreaterThan(6.5)->toBeLessThan(20.0)
        // Nothing is concluded by the process that was lost.
        ->and($frozen->fresh()->status)->toBe(QueryRequestStatus::Running);

    // The supervisor's next worker: the killed job stays reserved, the next request is taken.
    $this->worker = frozenWorker($this->database, 2);

    expect(frozenWorkerSignal($this->worker))->toBeNull($this->worker->getErrorOutput())
        ->and($next->fresh()->status)->toBe(QueryRequestStatus::Completed, $this->worker->getErrorOutput())
        ->and($frozen->fresh()->status)->toBe(QueryRequestStatus::Running)
        ->and(DB::table('jobs')->count())->toBe(1);

    // The slot the killed run held frees itself: it does not outlast the run's own window.
    expect((int) DB::table('cache_locks')->where('key', 'like', '%'.'conn:'.$silent->id.':slot:%')->max('expiration'))
        ->toBeGreaterThan(0)->toBeLessThanOrEqual(time() + 32);

    // `retry_after` (timeout + 30) has passed: the job is failed for its spent attempt, not run again.
    DB::table('jobs')->update(['reserved_at' => time() - 33]);

    $startedAt = microtime(true);
    $this->worker = frozenWorker($this->database, 2);

    expect(frozenWorkerSignal($this->worker))->toBeNull($this->worker->getErrorOutput())
        ->and(microtime(true) - $startedAt)->toBeLessThan(20.0)
        ->and($frozen->fresh()->status)->toBe(QueryRequestStatus::Failed, $this->worker->getErrorOutput())
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(AuditLog::where('action', 'request.execution_failed')->where('query_request_id', $frozen->id)->count())->toBe(1)
        ->and(str_contains((string) $frozen->fresh()->error_message, ExecuteQueryRequest::UNKNOWN_WRITE_NOTE))->toBe($type === StatementType::Write);
})->with([
    'PostgreSQL read' => ['pgsql', StatementType::Read],
    'PostgreSQL write' => ['pgsql', StatementType::Write],
    'MySQL read' => ['mysql', StatementType::Read],
    'MySQL write' => ['mysql', StatementType::Write],
]);

test('a write failed without a recorded outcome says that it may have been applied, a read does not', function (StatementType $type, string $exception, bool $noted) {
    $request = QueryRequest::factory()->create(['type' => $type, 'status' => QueryRequestStatus::Running]);

    (new ExecuteQueryRequest($request))->failed(new $exception('The job ended.'));

    expect($request->fresh()->status)->toBe(QueryRequestStatus::Failed)
        ->and(str_contains((string) $request->fresh()->error_message, ExecuteQueryRequest::UNKNOWN_WRITE_NOTE))->toBe($noted);
})->with([
    'a write delivered again' => [StatementType::Write, MaxAttemptsExceededException::class, true],
    'a read delivered again' => [StatementType::Read, MaxAttemptsExceededException::class, false],
    'a write that ran past its timeout' => [StatementType::Write, TimeoutExceededException::class, true],
    'a read that ran past its timeout' => [StatementType::Read, TimeoutExceededException::class, false],
]);

test('the message of a write the target refused stays as the target gave it', function () {
    $this->target = (string) tempnam(sys_get_temp_dir(), 'qp_target_');
    $connection = Connection::factory()->sqlite($this->target)->create();
    $request = QueryRequest::factory()->create([
        'team_id' => $connection->team_id,
        'connection_id' => $connection->id,
        'type' => StatementType::Write,
        'sql_original' => 'INSERT INTO missing (id) VALUES (1)',
        'sql_prepared' => 'INSERT INTO missing (id) VALUES (1)',
        'status' => QueryRequestStatus::Queued,
    ]);

    (new ExecuteQueryRequest($request))->handle(app(QueryExecutor::class));

    expect($request->fresh()->status)->toBe(QueryRequestStatus::Failed)
        ->and($request->fresh()->error_message)->toContain('no such table')
        ->not->toContain(ExecuteQueryRequest::UNKNOWN_WRITE_NOTE);
});

test('a write whose start cannot be audited is not sent, and does not say that it may have been applied', function (bool $storeStaysDown) {
    $this->target = (string) tempnam(sys_get_temp_dir(), 'qp_target_');
    $target = new PDO('sqlite:'.$this->target);
    $target->exec('CREATE TABLE notes (id INTEGER)');
    $connection = Connection::factory()->sqlite($this->target)->create();
    $request = QueryRequest::factory()->create([
        'team_id' => $connection->team_id,
        'connection_id' => $connection->id,
        'type' => StatementType::Write,
        'sql_original' => 'INSERT INTO notes (id) VALUES (1)',
        'sql_prepared' => 'INSERT INTO notes (id) VALUES (1)',
        'status' => QueryRequestStatus::Queued,
    ]);

    $real = app(AuditRecorder::class);
    $recorder = Mockery::mock(AuditRecorder::class);
    $recorder->shouldReceive('record')->andReturnUsing(function (mixed ...$arguments) use ($real, $storeStaysDown) {
        if ($storeStaysDown || $arguments[0] === 'request.execution_started') {
            throw new RuntimeException('audit store unavailable');
        }

        return $real->record(...$arguments);
    });
    app()->instance(AuditRecorder::class, $recorder);

    // Through the queue (sync), which calls failed() on whatever leaves the job.
    try {
        ExecuteQueryRequest::dispatchSync($request);
    } catch (RuntimeException) {
        // The store that stays down refuses the record of the failure too.
    }

    expect($request->fresh()->status)->toBe(QueryRequestStatus::Failed)
        ->and($request->fresh()->error_message)->toContain('audit store unavailable')
        ->not->toContain(ExecuteQueryRequest::UNKNOWN_WRITE_NOTE)
        ->and((int) $target->query('SELECT COUNT(*) FROM notes')->fetchColumn())->toBe(0);
})->with([
    'one record is refused' => [false],
    'the audit store stays down' => [true],
]);

test('the duration of a run does not count the time its start took to record', function () {
    $this->target = (string) tempnam(sys_get_temp_dir(), 'qp_target_');
    (new PDO('sqlite:'.$this->target))->exec('CREATE TABLE notes (id INTEGER)');
    $connection = Connection::factory()->sqlite($this->target)->create();
    $request = QueryRequest::factory()->create([
        'team_id' => $connection->team_id,
        'connection_id' => $connection->id,
        'type' => StatementType::Write,
        'sql_original' => 'INSERT INTO notes (id) VALUES (1)',
        'sql_prepared' => 'INSERT INTO notes (id) VALUES (1)',
        'status' => QueryRequestStatus::Queued,
    ]);

    $real = app(AuditRecorder::class);
    $recorder = Mockery::mock(AuditRecorder::class);
    $recorder->shouldReceive('record')->andReturnUsing(function (mixed ...$arguments) use ($real) {
        if ($arguments[0] === 'request.execution_started') {
            usleep(1_500_000);
        }

        return $real->record(...$arguments);
    });
    app()->instance(AuditRecorder::class, $recorder);

    app(QueryExecutor::class)->execute($request);

    expect($request->fresh()->status)->toBe(QueryRequestStatus::Completed)
        ->and($request->fresh()->duration_ms)->toBeLessThan(1000);
});

test('the backstop does not strike between the handler dropping the job and recording the failure', function () {
    if (! function_exists('pcntl_fork')) {
        $this->markTestSkipped('The time limit of a run needs pcntl.');
    }

    frozenAppDatabase($this);
    config(['queryproxy.execution_timeout' => 2]);

    $this->target = (string) tempnam(sys_get_temp_dir(), 'qp_target_');
    (new PDO('sqlite:'.$this->target))->exec('CREATE TABLE notes (id INTEGER)');
    $request = frozenQueued(Connection::factory()->sqlite($this->target)->create(), 'INSERT INTO notes (id) VALUES (1)', StatementType::Write);

    // `artisan` with two waits in it: the write returns only after the job's timeout (2), so Laravel's handler
    // runs, and the handler, having deleted the job, stays past the backstop (7) before it gets to failed().
    $slowed = <<<'PHP'
        require $argv[1].'/vendor/autoload.php';
        $app = require $argv[1].'/bootstrap/app.php';
        $app->booted(function () {
            $deleted = false;
            Illuminate\Support\Facades\DB::listen(function ($query) use (&$deleted) {
                if (str_starts_with($query->sql, 'INSERT INTO notes')) {
                    // The alarm interrupts this wait.
                    usleep(3_000_000);
                } elseif (str_starts_with($query->sql, 'delete from "jobs"')) {
                    $deleted = true;
                } elseif ($deleted && str_starts_with($query->sql, 'select * from "query_requests"')) {
                    $deleted = false;
                    for ($end = microtime(true) + 6; microtime(true) < $end;) {
                        usleep(100_000);
                    }
                }
            });
        });
        exit($app->handleCommand(new Symfony\Component\Console\Input\ArgvInput(['artisan', ...array_slice($argv, 2)])));
        PHP;

    $startedAt = microtime(true);
    $this->worker = frozenWorker($this->database, 2, [PHP_BINARY, '-r', $slowed, '--', base_path()]);

    // Laravel's own kill, after failed() has run to its end.
    expect(frozenWorkerSignal($this->worker))->toBe(SIGKILL, $this->worker->getErrorOutput())
        ->and(microtime(true) - $startedAt)->toBeGreaterThan(8.0)
        ->and($request->fresh()->status)->toBe(QueryRequestStatus::Failed, $this->worker->getErrorOutput())
        ->and($request->fresh()->error_message)->toContain('has timed out')
        ->toContain(ExecuteQueryRequest::UNKNOWN_WRITE_NOTE)
        ->and(AuditLog::where('action', 'request.execution_failed')->where('query_request_id', $request->id)->count())->toBe(1)
        ->and(DB::table('jobs')->count())->toBe(0);
});

test('a backstop leaves the alarm and its handler alone, so the handler still acts first', function () {
    if (! function_exists('pcntl_fork')) {
        $this->markTestSkipped('The time limit of a run needs pcntl.');
    }

    $previous = pcntl_signal_get_handler(SIGALRM);
    $async = pcntl_async_signals(true);
    $fired = false;
    $handler = function () use (&$fired): void {
        $fired = true;
    };

    try {
        pcntl_signal(SIGALRM, $handler);
        pcntl_alarm(1);

        $inside = ProcessDeadline::backstop(10, function () use (&$fired): mixed {
            for ($deadline = microtime(true) + 3; ! $fired && microtime(true) < $deadline;) {
                usleep(50_000);
            }

            return pcntl_signal_get_handler(SIGALRM);
        });

        expect($fired)->toBeTrue()
            ->and($inside)->toBe($handler)
            // The child is gone and reaped.
            ->and(pcntl_waitpid(-1, $status, WNOHANG))->toBe(-1);

        // Also when the work throws.
        expect(fn () => ProcessDeadline::backstop(10, fn () => throw new RuntimeException('gone')))->toThrow(RuntimeException::class, 'gone')
            ->and(pcntl_waitpid(-1, $status, WNOHANG))->toBe(-1);

        // On PID 1 a child's kill is never delivered, so there is no child.
        expect(ProcessDeadline::backstop(10, fn () => pcntl_waitpid(-1, $status, WNOHANG), processId: 1))->toBe(-1);
    } finally {
        pcntl_alarm(0);
        pcntl_signal(SIGALRM, $previous);
        pcntl_async_signals($async);
    }
});

test('a backstop outlives a stop signal and is called off when the job timeout handler takes over', function () {
    if (! function_exists('pcntl_fork')) {
        $this->markTestSkipped('The time limit of a run needs pcntl.');
    }

    $request = QueryRequest::factory()->create(['status' => QueryRequestStatus::Running]);

    ProcessDeadline::backstop(30, function () use ($request): void {
        $watchdog = (new ReflectionProperty(ProcessDeadline::class, 'watchdog'))->getValue();

        usleep(200_000);
        posix_kill($watchdog, SIGTERM);
        usleep(200_000);

        expect(pcntl_waitpid($watchdog, $status, WNOHANG))->toBe(0);

        // What the worker tells the running job when it is asked to stop: the job goes on.
        (new ExecuteQueryRequest($request))->interrupted(SIGTERM);

        expect(pcntl_waitpid($watchdog, $status, WNOHANG))->toBe(0);

        // And when its own timeout handler runs, before that deletes the job.
        (new ExecuteQueryRequest($request))->interrupted(SIGALRM);

        expect(pcntl_waitpid(-1, $status, WNOHANG))->toBe(-1);
    });

    // failed() calls it off too.
    ProcessDeadline::backstop(30, function () use ($request): void {
        (new ExecuteQueryRequest($request))->failed(new TimeoutExceededException('Timed out.'));

        expect(pcntl_waitpid(-1, $status, WNOHANG))->toBe(-1);
    });
});
