<?php

use App\Support\ExecutionTimeout;

/*
| Queue re-reservation window, derived from the query execution timeout.
|
| A job still running when `retry_after` elapses is handed to another worker
| (or, with tries=1, marked failed) while the first one keeps going. The
| window must therefore outlast the longest query plus the worker's own
| --timeout margin: execution_timeout + 30 seconds. An explicit
| *_QUEUE_RETRY_AFTER env value still wins. The timeout is resolved from the
| env variable through the same ExecutionTimeout rule queryproxy.php uses, so
| the two files cannot disagree and no load order between them matters.
*/
$executionTimeout = ExecutionTimeout::resolve(env('QUERYPROXY_EXECUTION_TIMEOUT', '300'));

$retryAfter = $executionTimeout + 30;

/*
| The `migrations` connection (ADR-002 Amendment, ADR-031) has its own window,
| derived from the migration timeout ceiling instead of the query execution
| timeout: ceiling + 30 seconds, resolved through the same ExecutionTimeout
| rule as config/queryproxy.php and docker/entrypoint.sh. MIGRATIONS_QUEUE_RETRY_AFTER
| overrides it.
*/
$migrationTimeout = ExecutionTimeout::resolveMigration(env('QUERYPROXY_MIGRATION_TIMEOUT', '3600'));

$migrationsRetryAfter = $migrationTimeout + 30;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Queue Connection Name
    |--------------------------------------------------------------------------
    |
    | Laravel's queue supports a variety of backends via a single, unified
    | API, giving you convenient access to each backend using identical
    | syntax for each. The default queue connection is defined below.
    |
    */

    'default' => env('QUEUE_CONNECTION', 'database'),

    /*
    |--------------------------------------------------------------------------
    | Queue Connections
    |--------------------------------------------------------------------------
    |
    | Here you may configure the connection options for every queue backend
    | used by your application. An example configuration is provided for
    | each backend supported by Laravel. You're also free to add more.
    |
    | Drivers: "sync", "database", "beanstalkd", "sqs", "redis",
    |          "deferred", "background", "failover", "null"
    |
    */

    'connections' => [

        'sync' => [
            'driver' => 'sync',
        ],

        'database' => [
            'driver' => 'database',
            'connection' => env('DB_QUEUE_CONNECTION'),
            'table' => env('DB_QUEUE_TABLE', 'jobs'),
            'queue' => env('DB_QUEUE', 'default'),
            'retry_after' => (int) env('DB_QUEUE_RETRY_AFTER', $retryAfter),
            'after_commit' => false,
        ],

        /*
        | Migration jobs: same `jobs` table and application database as the
        | default connection (so a run's chain can be dispatched in the same
        | transaction that records it), but a queue and a worker of their own.
        | The driver is fixed to `database` on purpose, whatever QUEUE_CONNECTION
        | says for queries.
        */
        'migrations' => [
            'driver' => 'database',
            'connection' => env('DB_QUEUE_CONNECTION'),
            'table' => env('DB_QUEUE_TABLE', 'jobs'),
            'queue' => 'migrations',
            'retry_after' => (int) env('MIGRATIONS_QUEUE_RETRY_AFTER', $migrationsRetryAfter),
            'after_commit' => false,
        ],

        'beanstalkd' => [
            'driver' => 'beanstalkd',
            'host' => env('BEANSTALKD_QUEUE_HOST', 'localhost'),
            'queue' => env('BEANSTALKD_QUEUE', 'default'),
            'retry_after' => (int) env('BEANSTALKD_QUEUE_RETRY_AFTER', $retryAfter),
            'block_for' => 0,
            'after_commit' => false,
        ],

        'sqs' => [
            'driver' => 'sqs',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'prefix' => env('SQS_PREFIX', 'https://sqs.us-east-1.amazonaws.com/your-account-id'),
            'queue' => env('SQS_QUEUE', 'default'),
            'suffix' => env('SQS_SUFFIX'),
            'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
            'after_commit' => false,
        ],

        'redis' => [
            'driver' => 'redis',
            'connection' => env('REDIS_QUEUE_CONNECTION', 'default'),
            'queue' => env('REDIS_QUEUE', 'default'),
            'retry_after' => (int) env('REDIS_QUEUE_RETRY_AFTER', $retryAfter),
            'block_for' => null,
            'after_commit' => false,
        ],

        'deferred' => [
            'driver' => 'deferred',
        ],

        'background' => [
            'driver' => 'background',
        ],

        'failover' => [
            'driver' => 'failover',
            'connections' => [
                'database',
                'deferred',
            ],
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Job Batching
    |--------------------------------------------------------------------------
    |
    | The following options configure the database and table that store job
    | batching information. These options can be updated to any database
    | connection and table which has been defined by your application.
    |
    */

    'batching' => [
        'database' => env('DB_CONNECTION', 'sqlite'),
        'table' => 'job_batches',
    ],

    /*
    |--------------------------------------------------------------------------
    | Failed Queue Jobs
    |--------------------------------------------------------------------------
    |
    | These options configure the behavior of failed queue job logging so you
    | can control how and where failed jobs are stored. Laravel ships with
    | support for storing failed jobs in a simple file or in a database.
    |
    | Supported drivers: "database-uuids", "dynamodb", "file", "null"
    |
    */

    'failed' => [
        'driver' => env('QUEUE_FAILED_DRIVER', 'database-uuids'),
        'database' => env('DB_CONNECTION', 'sqlite'),
        'table' => 'failed_jobs',
    ],

];
