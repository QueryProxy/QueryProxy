<?php

use App\Services\Doctor\Checks\QueueTimingCheck;
use App\Services\Doctor\CheckStatus;
use App\Support\ExecutionTimeout;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Log;

/**
 * ADR-002 Amendment: the `migrations` queue connection times itself from
 * QUERYPROXY_MIGRATION_TIMEOUT (ceiling + 30), never from the query execution
 * timeout, and the `queries` side stays as it was.
 */

/**
 * Evaluate config/queue.php with the given env overrides (null = unset),
 * restoring the original environment afterwards.
 *
 * @param  array<string, string|null>  $env
 * @return array<string, mixed>
 */
function loadMigrationQueueConfig(array $env): array
{
    $original = [];

    foreach ($env as $key => $value) {
        $original[$key] = [$_SERVER[$key] ?? null, $_ENV[$key] ?? null, getenv($key)];

        if ($value === null) {
            unset($_SERVER[$key], $_ENV[$key]);
            putenv($key);
        } else {
            $_SERVER[$key] = $_ENV[$key] = $value;
            putenv("{$key}={$value}");
        }
    }

    try {
        return require config_path('queue.php');
    } finally {
        foreach ($original as $key => [$server, $envValue, $putenv]) {
            unset($_SERVER[$key], $_ENV[$key]);
            putenv($key);

            if ($server !== null) {
                $_SERVER[$key] = $server;
            }

            if ($envValue !== null) {
                $_ENV[$key] = $envValue;
            }

            if ($putenv !== false) {
                putenv("{$key}={$putenv}");
            }
        }
    }
}

/**
 * @return array<string, null>
 */
function unsetMigrationRetryAfterEnv(): array
{
    return [
        'QUERYPROXY_MIGRATION_TIMEOUT' => null,
        'QUERYPROXY_EXECUTION_TIMEOUT' => null,
        'MIGRATIONS_QUEUE_RETRY_AFTER' => null,
        'DB_QUEUE_RETRY_AFTER' => null,
    ];
}

function startMigrationQueueWorker(string $connection): void
{
    event(new WorkerStarting($connection, 'migrations', new WorkerOptions));
}

test('the migrations connection retry_after is the migration timeout plus 30 by default', function () {
    $queue = loadMigrationQueueConfig(unsetMigrationRetryAfterEnv());

    expect($queue['connections']['migrations']['retry_after'])->toBe(ExecutionTimeout::MIGRATION_DEFAULT + 30)
        ->and($queue['connections']['migrations']['retry_after'])->toBe(3630);
});

test('the migrations retry_after follows QUERYPROXY_MIGRATION_TIMEOUT', function () {
    $queue = loadMigrationQueueConfig([...unsetMigrationRetryAfterEnv(), 'QUERYPROXY_MIGRATION_TIMEOUT' => '900']);

    expect($queue['connections']['migrations']['retry_after'])->toBe(930);
});

test('an invalid or oversized QUERYPROXY_MIGRATION_TIMEOUT resolves like ExecutionTimeout::resolveMigration', function (string $value) {
    $queue = loadMigrationQueueConfig([...unsetMigrationRetryAfterEnv(), 'QUERYPROXY_MIGRATION_TIMEOUT' => $value]);

    expect($queue['connections']['migrations']['retry_after'])->toBe(ExecutionTimeout::resolveMigration($value) + 30);
})->with(['text' => 'abc', 'zero' => '0', 'negative' => '-5', 'decimal' => '1.5', 'empty' => '', 'huge' => '999999999999999999999', 'above max' => '90000']);

test('the migrations window ignores the query execution timeout', function () {
    $queue = loadMigrationQueueConfig([
        ...unsetMigrationRetryAfterEnv(),
        'QUERYPROXY_EXECUTION_TIMEOUT' => '900',
        'QUERYPROXY_MIGRATION_TIMEOUT' => '1200',
    ]);

    expect($queue['connections']['migrations']['retry_after'])->toBe(1230)
        ->and($queue['connections']['database']['retry_after'])->toBe(930);
});

test('the default connection keeps its retry_after whatever the migration timeout is', function () {
    $before = loadMigrationQueueConfig(unsetMigrationRetryAfterEnv());
    $after = loadMigrationQueueConfig([...unsetMigrationRetryAfterEnv(), 'QUERYPROXY_MIGRATION_TIMEOUT' => '7200']);

    expect($before['connections']['database']['retry_after'])->toBe(330)
        ->and($after['connections']['database']['retry_after'])->toBe(330)
        ->and($after['connections']['redis']['retry_after'])->toBe(330)
        ->and($after['connections']['beanstalkd']['retry_after'])->toBe(330)
        ->and($after['default'])->toBe($before['default']);
});

test('an explicit MIGRATIONS_QUEUE_RETRY_AFTER wins', function () {
    $queue = loadMigrationQueueConfig([...unsetMigrationRetryAfterEnv(), 'MIGRATIONS_QUEUE_RETRY_AFTER' => '5000']);

    expect($queue['connections']['migrations']['retry_after'])->toBe(5000);
});

test('the migrations connection shares the jobs table but has a queue of its own', function () {
    $queue = loadMigrationQueueConfig(unsetMigrationRetryAfterEnv());
    $migrations = $queue['connections']['migrations'];

    expect($migrations['driver'])->toBe('database')
        ->and($migrations['table'])->toBe($queue['connections']['database']['table'])
        ->and($migrations['connection'])->toBe($queue['connections']['database']['connection'])
        ->and($migrations['queue'])->toBe('migrations')
        ->and($queue['connections']['database']['queue'])->not->toBe('migrations');
});

test('the loaded application config has a safe migrations retry_after', function () {
    expect((int) config('queue.connections.migrations.retry_after'))
        ->toBeGreaterThan((int) config('queryproxy.migrations.timeout') + QueueTimingCheck::WORKER_MARGIN);
});

test('a migrations worker warns when its retry_after does not exceed the migration timeout', function () {
    config([
        'queue.connections.migrations.retry_after' => 3600,
        'queryproxy.migrations.timeout' => 3600,
        'queryproxy.execution_timeout' => 300,
    ]);

    Log::spy();

    startMigrationQueueWorker('migrations');

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context) => str_contains($message, 'retry_after')
            && $context['queue_connection'] === 'migrations'
            && $context['migration_timeout'] === 3600)
        ->once();
});

test('a migrations worker is judged by the migration timeout, not the execution timeout', function () {
    config([
        // Far above the 300 s execution timeout, still below a one hour migration.
        'queue.connections.migrations.retry_after' => 1000,
        'queryproxy.migrations.timeout' => 3600,
        'queryproxy.execution_timeout' => 300,
    ]);

    Log::spy();

    startMigrationQueueWorker('migrations');

    Log::shouldHaveReceived('warning')->once();
});

test('a migrations worker stays quiet with a safe retry_after', function () {
    config([
        'queue.connections.migrations.retry_after' => 3630,
        'queryproxy.migrations.timeout' => 3600,
        'queryproxy.execution_timeout' => 300,
    ]);

    Log::spy();

    startMigrationQueueWorker('migrations');

    Log::shouldNotHaveReceived('warning');
});

test('a query worker is not judged by the migration timeout', function () {
    config([
        'queue.connections.database.retry_after' => 330,
        'queryproxy.migrations.timeout' => 3600,
        'queryproxy.execution_timeout' => 300,
    ]);

    Log::spy();

    event(new WorkerStarting('database', 'queries', new WorkerOptions));

    Log::shouldNotHaveReceived('warning');
});

test('Doctor queue_timing checks the migrations connection when the feature is on', function () {
    config([
        'queue.default' => 'database',
        'queue.connections.database.retry_after' => 330,
        'queryproxy.execution_timeout' => 300,
        'queryproxy.migrations.enabled' => true,
        'queryproxy.migrations.timeout' => 3600,
    ]);

    config(['queue.connections.migrations.retry_after' => 3610]);
    $result = (new QueueTimingCheck)->run();
    expect($result->status)->toBe(CheckStatus::Fail)
        ->and($result->message)->toContain('migration timeout')
        ->and($result->message)->toContain('QUERYPROXY_MIGRATION_TIMEOUT');

    config(['queue.connections.migrations.retry_after' => 3630]);
    expect((new QueueTimingCheck)->run()->status)->toBe(CheckStatus::Ok);
});

test('Doctor queue_timing still fails for the default queue when migrations are on', function () {
    config([
        'queue.default' => 'database',
        'queue.connections.database.retry_after' => 60,
        'queue.connections.migrations.retry_after' => 3630,
        'queryproxy.execution_timeout' => 300,
        'queryproxy.migrations.enabled' => true,
        'queryproxy.migrations.timeout' => 3600,
    ]);

    $result = (new QueueTimingCheck)->run();

    expect($result->status)->toBe(CheckStatus::Fail)
        ->and($result->message)->toContain('QUERYPROXY_EXECUTION_TIMEOUT');
});

test('Doctor queue_timing ignores the migrations connection while the feature is off', function () {
    config([
        'queue.default' => 'database',
        'queue.connections.database.retry_after' => 330,
        'queue.connections.migrations.retry_after' => 10,
        'queryproxy.execution_timeout' => 300,
        'queryproxy.migrations.enabled' => false,
        'queryproxy.migrations.timeout' => 3600,
    ]);

    expect((new QueueTimingCheck)->run()->status)->toBe(CheckStatus::Ok);
});

test('Doctor queue_timing still checks migrations when the default queue is sync', function () {
    config([
        'queue.default' => 'sync',
        'queue.connections.migrations.retry_after' => 100,
        'queryproxy.migrations.enabled' => true,
        'queryproxy.migrations.timeout' => 3600,
    ]);

    expect((new QueueTimingCheck)->run()->status)->toBe(CheckStatus::Fail);

    config(['queue.connections.migrations.retry_after' => 3630]);

    expect((new QueueTimingCheck)->run()->status)->toBe(CheckStatus::Ok);
});

test('supervisord runs one gated migrations worker with a short stop wait', function () {
    $conf = (string) file_get_contents(base_path('docker/supervisord.conf'));

    expect(substr_count($conf, '[program:worker-migrations]'))->toBe(1);

    preg_match('/\[program:worker-migrations\](.*?)(?=\n\[program:|\z)/s', $conf, $block);
    $program = $block[1] ?? '';

    expect($program)->toContain('queue:work migrations --queue=migrations --tries=1')
        ->and($program)->toContain('--timeout=%(ENV_QUERYPROXY_MIGRATION_WORKER_TIMEOUT)s')
        ->and($program)->toContain('autostart=%(ENV_QUERYPROXY_START_MIGRATION_WORKER)s')
        ->and($program)->toContain('numprocs=1')
        ->and($program)->toContain('stopwaitsecs=%(ENV_QUERYPROXY_MIGRATION_WORKER_STOP_WAIT)s');
});

test('the entrypoint resolves the migration timeout like ExecutionTimeout::resolveMigration', function (string $value) {
    $script = (string) file_get_contents(base_path('docker/entrypoint.sh'));

    expect(preg_match('/^resolve_timeout\(\) \{.*?^\}$/ms', $script, $function))->toBe(1);

    $command = sprintf(
        'bash -c %s 2>/dev/null',
        escapeshellarg($function[0].'; resolve_timeout QUERYPROXY_MIGRATION_TIMEOUT "$1" 3600; printf %s "$RESOLVED_TIMEOUT"').' _ '.escapeshellarg($value)
    );

    expect((int) shell_exec($command))->toBe(ExecutionTimeout::resolveMigration($value));
})->with([
    'default' => '3600',
    'plain' => '900',
    'leading zeros' => '0090',
    'zero' => '0',
    'text' => 'abc',
    'negative' => '-5',
    'at max' => '86400',
    'above max' => '86401',
    'huge' => '999999999999999999999',
]);

test('the entrypoint derives the migration worker timings', function () {
    $script = (string) file_get_contents(base_path('docker/entrypoint.sh'));

    expect($script)->toContain('QUERYPROXY_MIGRATION_WORKER_TIMEOUT=$((MIGRATION_TIMEOUT + 10))')
        ->and($script)->toContain('QUERYPROXY_MIGRATION_WORKER_STOP_WAIT=30');
});

/**
 * Run the entrypoint's own gate functions in bash and return what supervisord
 * would see in QUERYPROXY_START_MIGRATION_WORKER. A null value leaves the
 * variable unset.
 */
function migrationWorkerGate(?string $enabled, ?string $run): string
{
    $script = (string) file_get_contents(base_path('docker/entrypoint.sh'));

    foreach (['resolve_bool', 'resolve_migration_worker_gate'] as $name) {
        expect(preg_match('/^'.$name.'\(\) \{.*?^\}$/ms', $script, $function))->toBe(1);
        $functions[] = $function[0];
    }

    $env = [];

    foreach (['QUERYPROXY_MIGRATIONS_ENABLED' => $enabled, 'QUERYPROXY_RUN_MIGRATION_WORKER' => $run] as $key => $value) {
        if ($value !== null) {
            $env[] = $key.'='.escapeshellarg($value);
        }
    }

    $code = implode("\n", $functions)."\nresolve_migration_worker_gate\nprintf %s \"\$QUERYPROXY_START_MIGRATION_WORKER\"";

    return trim((string) shell_exec(sprintf(
        'env -u QUERYPROXY_MIGRATIONS_ENABLED -u QUERYPROXY_RUN_MIGRATION_WORKER %s bash -c %s 2>/dev/null',
        implode(' ', $env),
        escapeshellarg($code)
    )));
}

test('the migration worker starts only when the feature and the run switch are both on', function (?string $enabled, ?string $run, string $expected) {
    expect(migrationWorkerGate($enabled, $run))->toBe($expected);
})->with([
    'off, run unset' => [null, null, 'false'],
    'off, run true' => ['false', 'true', 'false'],
    'off, run false' => ['false', 'false', 'false'],
    'on, run unset (default true)' => ['true', null, 'true'],
    'on, run true' => ['true', 'true', 'true'],
    'on, run false' => ['true', 'false', 'false'],
    'on, run 0' => ['true', '0', 'false'],
    'enabled 1, run 1' => ['1', '1', 'true'],
    'enabled yes, run yes' => ['yes', 'yes', 'true'],
    'enabled on, run on' => ['on', 'on', 'true'],
    'enabled TRUE, run True' => ['TRUE', 'True', 'true'],
    'on, run typo' => ['true', 'ture', 'false'],
    'enabled typo, run true' => ['ture', 'true', 'false'],
    'enabled empty, run true' => ['', 'true', 'false'],
    'on, run empty (default true)' => ['true', '', 'true'],
]);

test('the entrypoint warns about a migration worker switch that is not a boolean', function () {
    $script = (string) file_get_contents(base_path('docker/entrypoint.sh'));
    preg_match('/^resolve_bool\(\) \{.*?^\}$/ms', $script, $function);

    $output = (string) shell_exec(sprintf(
        'bash -c %s 2>&1',
        escapeshellarg($function[0].'; resolve_bool QUERYPROXY_RUN_MIGRATION_WORKER ture; printf "result=%s" "$RESOLVED_BOOL"')
    ));

    expect($output)->toContain("[entrypoint] QUERYPROXY_RUN_MIGRATION_WORKER='ture' is not a boolean")
        ->and($output)->toContain('result=false');
});
