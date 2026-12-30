<?php

namespace App\Enums;

/**
 * Outcome of one migration inside a run (ADR-031).
 *
 * applied, not_applied, partial and unknown are what execution can prove;
 * resolved_applied is a dba stating by hand that the migration is in place.
 * not_applied, partial and unknown lock the target.
 *
 * Baseline: the graph below describes steps that execute. A baseline writes
 * its rows directly in their final state (run `succeeded` of kind `baseline`,
 * steps `resolved_applied`) inside one transaction; it does not walk the graph
 * and does not go through MigrationStateMachine.
 */
enum MigrationStepStatus: string
{
    case Pending = 'pending';
    case Running = 'running';
    /** PostgreSQL transaction: the xid is stored and COMMIT was sent. */
    case Committing = 'committing';
    case Applied = 'applied';
    case NotApplied = 'not_applied';
    case Partial = 'partial';
    case Unknown = 'unknown';
    case ResolvedApplied = 'resolved_applied';

    public function label(): string
    {
        return str_replace('_', ' ', ucfirst($this->value));
    }

    /** @return list<self> */
    public function allowedNext(): array
    {
        return match ($this) {
            self::Pending => [self::Running],
            self::Running => [self::Committing, self::Applied, self::NotApplied, self::Partial, self::Unknown],
            self::Committing => [self::Applied, self::NotApplied, self::Unknown],
            // A dba may state that a failed or doubtful migration is in place after all.
            self::NotApplied, self::Partial, self::Unknown => [self::ResolvedApplied],
            self::Applied, self::ResolvedApplied => [],
        };
    }

    public function canTransitionTo(self $next): bool
    {
        return in_array($next, $this->allowedNext(), true);
    }

    /** Steps that are in the target as far as QueryProxy knows. */
    public function isInLedger(): bool
    {
        return in_array($this, self::ledgerStatuses(), true);
    }

    /** @return list<self> */
    public static function ledgerStatuses(): array
    {
        return [self::Applied, self::ResolvedApplied];
    }

    /** Outcomes that stop the run and lock the target. */
    public function locksTarget(): bool
    {
        return in_array($this, [self::NotApplied, self::Partial, self::Unknown], true);
    }

    /** Semantic tone consumed by <x-ui.badge>; the palette itself lives in app.css. */
    public function tone(): string
    {
        return match ($this) {
            self::Pending => 'queued',
            self::Running, self::Committing => 'running',
            self::Applied, self::ResolvedApplied => 'ok',
            self::NotApplied => 'danger',
            self::Partial, self::Unknown => 'pending',
        };
    }
}
