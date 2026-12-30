<?php

namespace App\Services\Migrations;

use App\Models\ProjectMigration;

/**
 * The checksum that freezes a migration at publish time (ADR-031): SHA-256 over
 * the `up` and `down` scripts, each prefixed with its byte length so that no
 * script can borrow bytes from the other. A missing `down` script and an empty
 * one are the same thing.
 *
 * The executor computes it again before the first statement runs; a migration
 * whose stored scripts no longer match its checksum is not run.
 */
final class MigrationChecksum
{
    public static function for(string $upSql, ?string $downSql = null): string
    {
        $downSql ??= '';

        return hash('sha256', 'up:'.strlen($upSql)."\n".$upSql."\ndown:".strlen($downSql)."\n".$downSql);
    }

    public static function ofMigration(ProjectMigration $migration): string
    {
        return self::for((string) $migration->up_sql, $migration->down_sql);
    }

    /** Whether the stored scripts still match the checksum recorded at publish time. */
    public static function matches(ProjectMigration $migration): bool
    {
        return $migration->checksum !== null
            && hash_equals($migration->checksum, self::ofMigration($migration));
    }
}
