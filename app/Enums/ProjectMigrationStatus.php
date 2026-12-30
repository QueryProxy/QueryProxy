<?php

namespace App\Enums;

/**
 * Lifecycle of a migration inside its project (ADR-031): written as a draft,
 * published (numbered and frozen), possibly withdrawn while it is applied nowhere.
 */
enum ProjectMigrationStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Withdrawn = 'withdrawn';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    /** @return list<self> */
    public function allowedNext(): array
    {
        return match ($this) {
            self::Draft => [self::Published],
            self::Published => [self::Withdrawn],
            self::Withdrawn => [],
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
            self::Draft => 'neutral',
            self::Published => 'ok',
            self::Withdrawn => 'neutral',
        };
    }
}
