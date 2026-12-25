<?php

namespace App\Services\Migrations;

use App\Models\MigrationRun;

/**
 * What a stop request did: the run that carries it, and what became of the
 * cancel signal of a `kill`.
 */
final class MigrationStopResult
{
    public function __construct(
        public readonly MigrationRun $run,
        /** Whether the target accepted the cancel signal; null when none was sent (no `kill`, or no statement running). */
        public readonly ?bool $signalled,
    ) {}

    /** The statement may still be running: the `kill` can be asked for again. */
    public function signalFailed(): bool
    {
        return $this->signalled === false;
    }
}
