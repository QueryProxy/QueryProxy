<?php

namespace App\Enums;

/** Why a (project, connection) pair is locked (ADR-031). */
enum MigrationLockReason: string
{
    /** A statement failed: the step is not_applied or partial. */
    case Failed = 'failed';

    /** QueryProxy cannot tell whether the last statement was applied. */
    case Unknown = 'unknown';

    /** The worker died, or the container restarted, while the migration ran. */
    case Interrupted = 'interrupted';

    /** The run was cancelled while a statement was running. */
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
