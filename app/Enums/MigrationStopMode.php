<?php

namespace App\Enums;

/** How a running run is asked to stop (ADR-031). */
enum MigrationStopMode: string
{
    /** Finish the current statement, run no further one. */
    case AfterStatement = 'after_statement';

    /** Cancel the statement that is running on the target. */
    case Kill = 'kill';

    public function label(): string
    {
        return str_replace('_', ' ', ucfirst($this->value));
    }
}
