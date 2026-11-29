<?php

namespace App\Enums;

/** A run's place in the approval and execution flow (ADR-010, ADR-031). */
enum MigrationRunStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Queued = 'queued';
    case Running = 'running';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Stopped = 'stopped';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    /** @return list<self> */
    public function allowedNext(): array
    {
        return match ($this) {
            self::Pending => [self::Approved, self::Rejected, self::Cancelled],
            self::Approved => [self::Queued, self::Cancelled, self::Failed],
            self::Queued => [self::Running, self::Cancelled, self::Failed],
            self::Running => [self::Succeeded, self::Failed, self::Stopped],
            self::Succeeded, self::Failed, self::Stopped, self::Rejected, self::Cancelled => [],
        };
    }

    public function canTransitionTo(self $next): bool
    {
        return in_array($next, $this->allowedNext(), true);
    }

    public function isFinal(): bool
    {
        return $this->allowedNext() === [];
    }

    /** An open run holds its (project, connection) pair: at most one per pair. */
    public function isOpen(): bool
    {
        return ! $this->isFinal();
    }

    /** @return list<self> */
    public static function open(): array
    {
        return array_values(array_filter(self::cases(), fn (self $status) => $status->isOpen()));
    }

    /** Semantic tone consumed by <x-ui.badge>; the palette itself lives in app.css. */
    public function tone(): string
    {
        return match ($this) {
            self::Pending => 'pending',
            self::Approved, self::Queued => 'queued',
            self::Running => 'running',
            self::Succeeded => 'ok',
            self::Failed, self::Rejected => 'danger',
            self::Stopped, self::Cancelled => 'neutral',
        };
    }
}
