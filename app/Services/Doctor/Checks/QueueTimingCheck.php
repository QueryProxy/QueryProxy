<?php

namespace App\Services\Doctor\Checks;

use App\Services\Doctor\CheckResult;
use App\Services\Doctor\CheckStatus;

/**
 * `retry_after` must outlast the worker's own --timeout, which is the longest
 * a job may run plus a 10 second margin (docker/entrypoint.sh). Otherwise a
 * running job is handed to a second worker, or marked failed, while it still
 * runs.
 *
 * The default queue is held to the query execution timeout. With migration
 * management on, the `migrations` connection is checked as well, against the
 * migration timeout ceiling (ADR-002 Amendment).
 */
class QueueTimingCheck extends BaseCheck
{
    /** Seconds the worker's --timeout adds to the execution timeout. */
    public const WORKER_MARGIN = 10;

    /** Name of the queue connection migration jobs run on. */
    public const MIGRATIONS_CONNECTION = 'migrations';

    public function name(): string
    {
        return 'queue_timing';
    }

    public function run(): CheckResult
    {
        $queue = (string) config('queue.default');
        $queries = $this->checkConnection(
            $queue,
            (int) config('queryproxy.execution_timeout'),
            'execution timeout',
            'QUERYPROXY_EXECUTION_TIMEOUT',
            'query',
        );

        if (! (bool) config('queryproxy.migrations.enabled')) {
            return $queries;
        }

        $migrations = $this->checkConnection(
            self::MIGRATIONS_CONNECTION,
            (int) config('queryproxy.migrations.timeout'),
            'migration timeout',
            'QUERYPROXY_MIGRATION_TIMEOUT',
            'migration',
        );

        // The first problem wins; a skipped default queue (sync) says nothing
        // about the migrations connection, which is real either way.
        if ($queries->status === CheckStatus::Fail) {
            return $this->fail($queries->message.($migrations->status === CheckStatus::Fail ? ' '.$migrations->message : ''));
        }

        if ($migrations->status === CheckStatus::Fail) {
            return $migrations;
        }

        if ($migrations->status === CheckStatus::Skip) {
            return $queries;
        }

        if ($queries->status === CheckStatus::Skip) {
            return $migrations;
        }

        return $this->ok($queries->message.' '.$migrations->message);
    }

    private function checkConnection(string $connection, int $timeout, string $timeoutLabel, string $envName, string $noun): CheckResult
    {
        $retryAfter = config("queue.connections.{$connection}.retry_after");

        if ($retryAfter === null) {
            return $this->skip("The \"{$connection}\" queue connection has no retry_after.");
        }

        // Derived the same way as docker/entrypoint.sh, which ignores any
        // QUERYPROXY_*WORKER_TIMEOUT set by the operator.
        $workerTimeout = $timeout + self::WORKER_MARGIN;

        if ((int) $retryAfter <= $workerTimeout) {
            return $this->fail("retry_after ({$retryAfter}s) is not greater than the worker timeout ({$workerTimeout}s, {$timeoutLabel} {$timeout}s); a long {$noun} would be started a second time. Raise {$connection} retry_after or lower {$envName}.");
        }

        return $this->ok("retry_after {$retryAfter}s > worker timeout {$workerTimeout}s ({$timeoutLabel} {$timeout}s).");
    }
}
