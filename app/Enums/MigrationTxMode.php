<?php

namespace App\Enums;

/**
 * How a migration runs on its target, decided at publish time (ADR-031).
 *
 * transactional     - PostgreSQL: the whole migration in one transaction.
 * per_statement     - MySQL/MariaDB: statement by statement, DDL is not transactional.
 * non_transactional - PostgreSQL: a statement that cannot run in a transaction
 *                     block (for example CREATE INDEX CONCURRENTLY), alone in its migration.
 */
enum MigrationTxMode: string
{
    case Transactional = 'transactional';
    case PerStatement = 'per_statement';
    case NonTransactional = 'non_transactional';

    public function label(): string
    {
        return str_replace('_', ' ', ucfirst($this->value));
    }

    /** Whether a failure half-way can leave the target partly changed. */
    public function canLeavePartialChanges(): bool
    {
        return $this !== self::Transactional;
    }
}
