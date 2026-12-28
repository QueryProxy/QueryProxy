<?php

namespace Tests\Support;

use Illuminate\Database\SQLiteConnection;
use PDO;
use PDOException;

/**
 * A migration target that answers the executor's session setup and refuses the
 * first statement with the given driver message. Nothing connects anywhere; the
 * refusal reaches the caller as Laravel's QueryException, statement and all.
 */
class FailingTargetConnection extends SQLiteConnection
{
    public function __construct(private readonly string $driverMessage)
    {
        parent::__construct(new PDO('sqlite::memory:'), ':memory:');
    }

    public function selectOne($query, $bindings = [], $useReadPdo = true)
    {
        return (object) ['version' => 'PostgreSQL 17.6', 'num' => '170000', 'xid' => '1'];
    }

    public function affectingStatement($query, $bindings = [])
    {
        return $this->run($query, $bindings, fn () => throw new PDOException($this->driverMessage));
    }
}
