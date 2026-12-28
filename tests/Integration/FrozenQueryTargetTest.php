<?php

/*
 * A real PostgreSQL, MySQL or MariaDB target that stops answering in the middle
 * of a query run, against the real query worker. The frozen connection goes
 * through tests/Support/silent_target.php in proxy mode, which stops relaying
 * right after it passed the chosen message on. A target that never answers at
 * all is in tests/Feature/FrozenQueryTargetTest.php.
 *
 * Also here: what a run that only takes too long does, on a target that is not
 * frozen.
 *
 * Group "integration"; skipped without QUERYPROXY_IT_* or on another driver.
 */

use App\Enums\DbDriver;
use App\Enums\QueryRequestStatus;
use App\Jobs\ExecuteQueryRequest;
use App\Models\AuditLog;
use App\Models\QueryRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;
use Tests\Integration\IntegrationTarget;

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

    $this->it = IntegrationTarget::start(nums: true);
});

afterEach(function () {
    $this->worker?->stop(0);
    // Closing the stand-in closes its sessions on the server, so the fixtures can be dropped.
    $this->proxy?->stop(0);

    if (isset($this->it)) {
        $this->it->stop();
    }
});

/** Queue the run with $timeout as the execution timeout, which the job takes with it. */
function dispatchQueryRun(QueryRequest $request, int $timeout): QueryRequest
{
    config(['queryproxy.execution_timeout' => $timeout]);

    // Without the name of the test's own application database connection, which the worker does not know.
    ExecuteQueryRequest::dispatch($request->fresh()->setConnection(null))->onConnection('database');

    return $request;
}

/** A `queries` worker on the SQLite application database that exits after one job, started the way supervisord starts it. */
function queryWorker(int $timeout): Process
{
    $database = (string) config('database.connections.it_app.database');

    $process = new Process([PHP_BINARY, base_path('artisan'), 'queue:work', 'database', '--queue=queries', '--tries=1', '--timeout='.($timeout + 10), '--max-jobs=1', '--stop-when-empty'], base_path(), [
        'APP_ENV' => 'testing',
        'APP_KEY' => (string) config('app.key'),
        // Never a cached configuration: it could name the developer's database.
        'APP_CONFIG_CACHE' => $database.'.no-config-cache.php',
        'DB_CONNECTION' => 'sqlite',
        'DB_DATABASE' => $database,
        'DB_URL' => '',
        'DB_QUEUE_CONNECTION' => false,
        'DB_QUEUE_RETRY_AFTER' => false,
        'QUEUE_CONNECTION' => 'database',
        'CACHE_STORE' => 'database',
        'MAIL_MAILER' => 'array',
        'LOG_CHANNEL' => 'stderr',
        'QUERYPROXY_EXECUTION_TIMEOUT' => (string) $timeout,
    ]);

    $process->setTimeout(90)->start();

    return $process;
}

/** The signal that ended the worker, or null when it exited by itself. */
function queryWorkerSignal(Process $worker): ?int
{
    try {
        $worker->wait();
    } catch (ProcessSignaledException) {
        // What a deadline does.
    }

    return $worker->hasBeenSignaled() ? $worker->getTermSignal() : null;
}

/** @return array{0: Process, 1: int} the stand-in and the port it listens on */
function freezingProxy(string $marker, string $side): array
{
    $process = new Process([PHP_BINARY, base_path('tests/Support/silent_target.php'), 'proxy', IntegrationTarget::env('HOST'), IntegrationTarget::env('PORT'), $marker, $side]);
    $process->start();
    $process->waitUntil(fn (string $stream, string $output) => str_contains($output, "\n"));

    return [$process, (int) $process->getOutput()];
}

/**
 * @return array<string, array{0: string, 1: string, 2: string, 3: int, 4: string, 5: string, 6: int, 7: int, 8: bool}>
 *                                                                                                                      driver family ("mysql" for both), request type, SQL, statements in it, the message
 *                                                                                                                      after which the target is silent, who sends it, rows left in the sink, execution
 *                                                                                                                      timeout, whether the target is still frozen when the job is delivered again
 */
dataset('query freezes', [
    'PostgreSQL, while the session is prepared' => ['pgsql', 'read', 'SELECT id FROM {items}', 1, 'TRANSACTION READ ONLY', 'client', 0, 7, false],
    // CONCAT: the marker is in what the server sends, not in the SQL.
    'PostgreSQL, while a result is streamed' => ['pgsql', 'read', "SELECT CONCAT('freeze', 'here'), a.n FROM {nums} a, {nums} b", 1, 'freezehere', 'server', 0, 7, false],
    // Frozen on the message that carries the SQL, the prepare: the write never runs, and nobody can tell from here.
    'PostgreSQL, while a write is sent' => ['pgsql', 'write', 'INSERT INTO {sink} VALUES (41)', 1, 'VALUES (41)', 'client', 0, 7, false],
    // The stop sent to a frozen target is given up on after 5 seconds (pgsql) or 8 (MySQL, MariaDB); the timeout
    // is longer than that, as any real setting is, or Laravel's alarm would end the worker that sends it.
    'PostgreSQL, while the COMMIT is awaited' => ['pgsql', 'write', 'INSERT INTO {sink} VALUES (41); INSERT INTO {sink} VALUES (42)', 2, 'COMMIT', 'client', 2, 9, true],
    'MySQL or MariaDB, while the session is prepared' => ['mysql', 'read', 'SELECT id FROM {items}', 1, 'TRANSACTION READ ONLY', 'client', 0, 7, false],
    'MySQL or MariaDB, while a result is streamed' => ['mysql', 'read', "SELECT CONCAT('freeze', 'here'), a.n FROM {nums} a, {nums} b", 1, 'freezehere', 'server', 0, 7, false],
    'MySQL or MariaDB, while a write is sent' => ['mysql', 'write', 'INSERT INTO {sink} VALUES (41)', 1, 'VALUES (41)', 'client', 0, 7, false],
    'MySQL or MariaDB, while the COMMIT is awaited' => ['mysql', 'write', 'INSERT INTO {sink} VALUES (41); INSERT INTO {sink} VALUES (42)', 2, 'COMMIT', 'client', 2, 12, true],
]);

test('a target that freezes mid-run costs one worker a few seconds past the timeout; the next request completes and no write is sent again', function (string $family, string $type, string $sql, int $statements, string $marker, string $side, int $rows, int $timeout, bool $stillFrozen) {
    $onPostgres = IntegrationTarget::driver() === DbDriver::Pgsql;

    if ($onPostgres !== ($family === 'pgsql')) {
        $this->markTestSkipped("The {$family} freeze points only.");
    }

    [$this->proxy, $port] = freezingProxy($marker, $side);
    // No TLS: the stand-in has to read the messages. Saved afterwards, a new connection is given the default settings.
    $frozenConnection = $this->it->connection();
    $frozenConnection->forceFill(['host' => '127.0.0.1', 'port' => (string) $port, 'options' => []])->save();

    DB::table('jobs')->delete();
    $frozen = dispatchQueryRun($this->it->request($frozenConnection, $sql, $type, ['statement_count' => $statements]), $timeout);
    $next = dispatchQueryRun($this->it->request($this->it->connection(), "UPDATE {items} SET label = 'healthy' WHERE id = 1", 'write'), $timeout);

    $startedAt = microtime(true);
    $this->worker = queryWorker($timeout);

    expect(queryWorkerSignal($this->worker))->toBe(SIGKILL, $this->worker->getErrorOutput())
        // The timeout and the grace (5): Laravel's handler, at the timeout, could not act.
        ->and(microtime(true) - $startedAt)->toBeGreaterThan($timeout + 4.5)->toBeLessThan($timeout + 23.0)
        ->and($frozen->fresh()->status)->toBe(QueryRequestStatus::Running);

    $this->worker = queryWorker($timeout);

    expect(queryWorkerSignal($this->worker))->toBeNull($this->worker->getErrorOutput())
        ->and($next->fresh()->status)->toBe(QueryRequestStatus::Completed, $this->worker->getErrorOutput())
        ->and($this->it->itemLabel(1))->toBe('healthy')
        ->and($frozen->fresh()->status)->toBe(QueryRequestStatus::Running);

    if (! $stillFrozen) {
        // The stop sent to the target is refused at once instead of waited for.
        $this->proxy->stop(0);
    }

    // `retry_after` has passed.
    DB::table('jobs')->update(['reserved_at' => time() - $timeout - 31]);

    $startedAt = microtime(true);
    $this->worker = queryWorker($timeout);

    expect(queryWorkerSignal($this->worker))->toBeNull($this->worker->getErrorOutput())
        ->and(microtime(true) - $startedAt)->toBeLessThan(25.0)
        ->and($frozen->fresh()->status)->toBe(QueryRequestStatus::Failed, $this->worker->getErrorOutput())
        ->and($frozen->fresh()->result_path)->toBeNull()
        ->and(str_contains((string) $frozen->fresh()->error_message, ExecuteQueryRequest::UNKNOWN_WRITE_NOTE))->toBe($type === 'write')
        ->and(AuditLog::where('action', 'request.execution_started')->where('query_request_id', $frozen->id)->count())->toBe(1)
        ->and(AuditLog::where('action', 'request.execution_failed')->where('query_request_id', $frozen->id)->count())->toBe(1)
        ->and(DB::table('jobs')->count())->toBe(0);

    $this->proxy->stop(0);

    // Sent once or not at all.
    expect($this->it->sinkCount())->toBe($rows);
})->with('query freezes');

test('on a target that is not frozen, a statement past its time limit fails the request at once, as before', function () {
    // Statement timeout = 7 - 5 = 2 seconds.
    $request = dispatchQueryRun($this->it->request($this->it->connection(), $this->it->heavyRead()), 7);

    $this->worker = queryWorker(7);

    expect(queryWorkerSignal($this->worker))->toBeNull($this->worker->getErrorOutput())
        ->and($request->fresh()->status)->toBe(QueryRequestStatus::Failed, $this->worker->getErrorOutput())
        ->and($request->fresh()->duration_ms)->toBeLessThan(7000)
        ->and($request->fresh()->error_message)->not->toContain('has timed out')
        ->and(AuditLog::where('action', 'request.execution_failed')->where('query_request_id', $request->id)->count())->toBe(1)
        ->and(DB::table('jobs')->count())->toBe(0);
});

test('a run whose statements together outlast the job timeout is still ended by Laravel\'s handler, not by the backstop', function () {
    // Each statement is inside the statement timeout (4 seconds); the four of them are not inside the job's 9.
    $sleeping = IntegrationTarget::driver() === DbDriver::Pgsql
        ? 'INSERT INTO {sink} SELECT 1 FROM pg_sleep(2.5)'
        : 'INSERT INTO {sink} SELECT SLEEP(2.5) + 1';
    $request = dispatchQueryRun($this->it->request($this->it->connection(), implode('; ', array_fill(0, 4, $sleeping)), 'write', ['statement_count' => 4]), 9);

    $startedAt = microtime(true);
    $this->worker = queryWorker(9);

    // Laravel kills its worker once it has recorded the failure.
    expect(queryWorkerSignal($this->worker))->toBe(SIGKILL, $this->worker->getErrorOutput())
        ->and(microtime(true) - $startedAt)->toBeLessThan(9 + ExecuteQueryRequest::DEADLINE_GRACE)
        ->and($request->fresh()->status)->toBe(QueryRequestStatus::Failed, $this->worker->getErrorOutput())
        ->and($request->fresh()->error_message)->toContain('has timed out')
        // Nobody recorded how the write ended, so the message does not rule it out.
        ->toContain(ExecuteQueryRequest::UNKNOWN_WRITE_NOTE)
        ->and(AuditLog::where('action', 'request.execution_failed')->where('query_request_id', $request->id)->sole()->metadata['source'])->toBe('job_failed')
        ->and(DB::table('jobs')->count())->toBe(0)
        // Never committed.
        ->and($this->it->sinkCount())->toBe(0);
});

test('a MySQL write that no server limit cuts is given up on after the grace, and said to be possibly applied', function () {
    // MariaDB and PostgreSQL cut a write themselves, at the statement timeout; MAX_EXECUTION_TIME is for reads.
    if (IntegrationTarget::driver() !== DbDriver::Mysql) {
        $this->markTestSkipped('MySQL only.');
    }

    // Longer than the timeout (8) and the grace (5) together.
    $request = dispatchQueryRun($this->it->request($this->it->connection(), 'INSERT INTO {sink} SELECT SLEEP(16) + 1', 'write'), 8);

    $startedAt = microtime(true);
    $this->worker = queryWorker(8);

    expect(queryWorkerSignal($this->worker))->toBe(SIGKILL, $this->worker->getErrorOutput())
        ->and(microtime(true) - $startedAt)->toBeGreaterThan(12.5)->toBeLessThan(16.0)
        ->and($request->fresh()->status)->toBe(QueryRequestStatus::Running);

    // MySQL goes on with the statement although its client is gone.
    for ($deadline = microtime(true) + 20; $this->it->sinkCount() === 0 && microtime(true) < $deadline;) {
        usleep(200_000);
    }

    DB::table('jobs')->update(['reserved_at' => time() - 39]);
    $this->worker = queryWorker(8);

    expect(queryWorkerSignal($this->worker))->toBeNull($this->worker->getErrorOutput())
        ->and($request->fresh()->status)->toBe(QueryRequestStatus::Failed, $this->worker->getErrorOutput())
        ->and($request->fresh()->error_message)->toContain(ExecuteQueryRequest::UNKNOWN_WRITE_NOTE)
        ->and(AuditLog::where('action', 'request.execution_failed')->where('query_request_id', $request->id)->count())->toBe(1)
        ->and(DB::table('jobs')->count())->toBe(0)
        // Applied, as the message says it may have been, and once.
        ->and($this->it->sinkCount())->toBe(1);
});
