<?php

namespace App\Enums;

/**
 * State of one (project, connection) pair (ADR-031).
 *
 * ready   - no run is executing; a new run may be opened.
 * running - a run is executing on the target (active_run_id names it).
 * locked  - a failed or interrupted migration stopped the run; only a dba
 *           resolving it (mark as applied, retry) moves the pair on.
 */
enum MigrationTargetState: string
{
    case Ready = 'ready';
    case Running = 'running';
    case Locked = 'locked';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    /** @return list<self> */
    public function allowedNext(): array
    {
        return match ($this) {
            self::Ready => [self::Running],
            // Running to Ready: the run finished, or was stopped with proof that nothing changed.
            self::Running => [self::Ready, self::Locked],
            // Locked to Running: the retry run starts. Locked to Ready: a dba unlocked the pair.
            self::Locked => [self::Ready, self::Running],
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
            self::Ready => 'ok',
            self::Running => 'running',
            self::Locked => 'danger',
        };
    }
}
