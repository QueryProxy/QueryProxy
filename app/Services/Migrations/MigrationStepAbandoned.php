<?php

namespace App\Services\Migrations;

use RuntimeException;

/**
 * The executor can no longer say what became of its step: the application
 * database stayed unreachable after a statement ran, the COMMIT was sent but not
 * acknowledged, the worker lost its claim to the reaper, or the connection to the
 * target dropped inside a PostgreSQL transaction. It writes nothing more and
 * closes the target session (which rolls an open transaction back); the records
 * stay at `started` / `committing`, which is exactly what the reaper classifies.
 * Nothing is ever run again because of it.
 */
class MigrationStepAbandoned extends RuntimeException {}
