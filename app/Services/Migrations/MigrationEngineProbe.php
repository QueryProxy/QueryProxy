<?php

namespace App\Services\Migrations;

use App\Models\Connection;
use App\Services\Connections\DynamicConnectionFactory;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The one place that tells whether the server behind a pgsql connection is a
 * system migrations do not support (ADR-031, K-8): CockroachDB and YugabyteDB
 * are reached through the same driver, and only version() tells them apart.
 *
 * It is asked when a connection is made a target (version()), and again on the
 * migration session before the first statement, because a connection can be
 * pointed at another server afterwards.
 */
class MigrationEngineProbe
{
    public const UNSUPPORTED_MESSAGE = 'CockroachDB and YugabyteDB targets are not supported for migrations.';

    public function __construct(private readonly DynamicConnectionFactory $factory) {}

    public static function isUnsupportedPgsql(string $version): bool
    {
        return str_starts_with($version, 'CockroachDB') || str_contains($version, '-YB-') || str_contains($version, 'YugabyteDB');
    }

    /**
     * What the server of a pgsql connection answers to version(), asked on a
     * short-lived session whose connect time is bounded.
     *
     * @throws Throwable when no session can be had; the message may name the host and the user, so it is for the application log only
     */
    public function version(Connection $connection): string
    {
        try {
            // The control session is the one with a short connect timeout.
            $name = $this->factory->configureControl($connection);

            return (string) DB::connection($name)->scalar('SELECT version()');
        } finally {
            $this->factory->purge($connection);
        }
    }
}
