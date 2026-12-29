<?php

namespace App\Models;

use App\Enums\MigrationTxMode;
use App\Enums\ProjectMigrationStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A migration of a project: an `up` script and an optional `down` script
 * (ADR-031). Named ProjectMigration so it does not clash with Laravel's own
 * Migration class.
 *
 * sequence, status, tx_mode, checksum and the publish columns are set by the
 * authoring service when the migration is published; they are not fillable.
 */
#[Fillable(['project_id', 'title', 'up_sql', 'down_sql', 'timeout_seconds', 'created_by'])]
class ProjectMigration extends Model
{
    use HasFactory;

    protected $attributes = [
        'status' => 'draft',
    ];

    protected function casts(): array
    {
        return [
            'project_id' => 'integer',
            'created_by' => 'integer',
            'published_by' => 'integer',
            'sequence' => 'integer',
            'status' => ProjectMigrationStatus::class,
            'tx_mode' => MigrationTxMode::class,
            'timeout_seconds' => 'integer',
            'published_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(MigrationProject::class, 'project_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by')->withTrashed();
    }

    public function steps(): HasMany
    {
        return $this->hasMany(MigrationStep::class, 'migration_id');
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', ProjectMigrationStatus::Published);
    }

    public function isDraft(): bool
    {
        return $this->status === ProjectMigrationStatus::Draft;
    }
}
