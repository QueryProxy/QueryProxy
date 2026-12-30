<?php

namespace App\Services\Migrations;

use App\Jobs\ApplyMigrationStep;
use App\Models\MigrationStep;
use App\Services\Migrations\Contracts\DispatchesMigrationSteps;

/**
 * Puts a step on the `migrations` queue connection (ADR-031).
 *
 * That connection always uses the `database` driver and writes its job row to
 * the application database, so when the caller is inside a transaction the job
 * row is part of it: an approval, or a step that was just recorded as applied,
 * and the dispatch of the next step commit or roll back together. The job is
 * never run inline, whatever QUEUE_CONNECTION says for queries.
 */
class MigrationStepDispatcher implements DispatchesMigrationSteps
{
    public function dispatchStep(MigrationStep $step): void
    {
        dispatch(new ApplyMigrationStep($step));
    }
}
