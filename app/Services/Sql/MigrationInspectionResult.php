<?php

namespace App\Services\Sql;

use App\Enums\MigrationTxMode;
use App\Enums\StatementType;

/**
 * What SqlInspector::inspectMigration() found in a migration script
 * (ADR-031): the statements, each with the SQL that will be sent to the
 * target, and the transaction mode the migration runs in.
 */
final class MigrationInspectionResult
{
    /**
     * @param  list<StatementInfo>  $statements  executable statements, in script order
     * @param  list<string>  $violations
     * @param  ?MigrationTxMode  $txMode  null when the script is refused
     */
    public function __construct(
        public readonly array $statements,
        public readonly array $violations,
        public readonly ?MigrationTxMode $txMode,
    ) {}

    public function passes(): bool
    {
        return $this->violations === [] && $this->txMode !== null;
    }

    /**
     * The SQL of each statement as it is sent to the target, one by one.
     *
     * @return list<string>
     */
    public function preparedStatements(): array
    {
        return array_map(fn (StatementInfo $s): string => $s->preparedSql, $this->statements);
    }

    /** Overall type: read only when every statement reads. */
    public function type(): StatementType
    {
        foreach ($this->statements as $statement) {
            if ($statement->type === StatementType::Write) {
                return StatementType::Write;
            }
        }

        return StatementType::Read;
    }

    /** True when any statement is DDL (CREATE / ALTER / DROP / TRUNCATE / RENAME). */
    public function hasDdl(): bool
    {
        foreach ($this->statements as $statement) {
            if ($statement->isDdl) {
                return true;
            }
        }

        return false;
    }
}
