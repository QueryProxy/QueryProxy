<?php

namespace App\Services\Migrations\Contracts;

use App\Models\MigrationStep;

/**
 * Hands a step to the `migrations` queue (ADR-031). The approval service calls
 * it for the first step of a run it has just approved; the step job calls it
 * for the next one. The job class and the binding of this contract belong to
 * the execution phase.
 *
 * It is called inside the approval transaction, so an implementation must only
 * enqueue (the `migrations` connection writes its job row to the application
 * database, which makes the approval and the first dispatch one unit): if it
 * throws, the approval is undone and the run stays pending.
 */
interface DispatchesMigrationSteps
{
    public function dispatchStep(MigrationStep $step): void;
}
