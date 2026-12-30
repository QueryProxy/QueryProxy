<?php

namespace App\Models;

use App\Enums\MigrationRunKind;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStopMode;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One request to apply (or roll back) migrations on a target, decided through
 * the approval flow (ADR-010, ADR-031). It is not a query_requests row.
 *
 * status and the decision, stop and timing columns change only through
 * MigrationStateMachine and the approval service, never by mass assignment.
 */
#[Fillable([
    'project_id', 'connection_id', 'kind', 'from_sequence', 'to_sequence',
    'retry_of_run_id', 'requested_by', 'note',
])]
class MigrationRun extends Model
{
    use HasFactory;

    protected $attributes = [
        'kind' => 'apply',
        'status' => 'pending',
    ];

    protected function casts(): array
    {
        return [
            'project_id' => 'integer',
            'connection_id' => 'integer',
            'retry_of_run_id' => 'integer',
            'requested_by' => 'integer',
            'reviewed_by' => 'integer',
            'stop_requested_by' => 'integer',
            'kind' => MigrationRunKind::class,
            'status' => MigrationRunStatus::class,
            'stop_mode' => MigrationStopMode::class,
            'from_sequence' => 'integer',
            'to_sequence' => 'integer',
            'reviewed_at' => 'datetime',
            'reminded_at' => 'datetime',
            'chat_renewed_at' => 'datetime',
            'stop_requested_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(MigrationProject::class, 'project_id');
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(Connection::class);
    }

    public function requester(): BelongsTo
    {
        // Soft-deleted users stay visible: the run history must keep its names.
        return $this->belongsTo(User::class, 'requested_by')->withTrashed();
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by')->withTrashed();
    }

    public function stopRequester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'stop_requested_by')->withTrashed();
    }

    public function retriedRun(): BelongsTo
    {
        return $this->belongsTo(self::class, 'retry_of_run_id');
    }

    public function steps(): HasMany
    {
        return $this->hasMany(MigrationStep::class, 'run_id')->orderBy('sequence');
    }

    /** The (project, connection) row this run holds or held. */
    public function target(): ?MigrationTarget
    {
        return MigrationTarget::query()
            ->where('project_id', $this->project_id)
            ->where('connection_id', $this->connection_id)
            ->first();
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', MigrationRunStatus::open());
    }

    public function isOpen(): bool
    {
        return $this->status->isOpen();
    }
}
