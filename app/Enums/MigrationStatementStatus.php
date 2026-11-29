<?php

namespace App\Enums;

/**
 * One statement of a step. A row is written as `started` before the statement
 * is sent to the target (intent first, ADR-031), so there is no pending state.
 */
enum MigrationStatementStatus: string
{
    case Started = 'started';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    /** QueryProxy cannot tell whether the statement took effect. */
    case Unknown = 'unknown';
    /** The statement succeeded inside a PostgreSQL transaction that was rolled back. */
    case RolledBack = 'rolled_back';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return str_replace('_', ' ', ucfirst($this->value));
    }

    /** @return list<self> */
    public function allowedNext(): array
    {
        return match ($this) {
            self::Started => [self::Succeeded, self::Failed, self::Unknown, self::RolledBack, self::Cancelled],
            self::Succeeded => [self::RolledBack],
            self::Failed, self::Unknown, self::RolledBack, self::Cancelled => [],
        };
    }

    public function canTransitionTo(self $next): bool
    {
        return in_array($next, $this->allowedNext(), true);
    }

    /** Semantic tone consumed by <x-ui.badge>; the palette itself lives in app.css. */
    public function tone(): string
    {
        return match ($this) {
            self::Started => 'running',
            self::Succeeded => 'ok',
            self::Failed => 'danger',
            self::Unknown => 'pending',
            self::RolledBack, self::Cancelled => 'neutral',
        };
    }
}
