<?php

namespace App\Models;

use App\Enums\MigrationLockReason;
use App\Enums\MigrationTargetState;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One (project, connection) pair: the claim target of the state machine and
 * the owner of a ledger (ADR-031).
 *
 * state, active_run_id, locked_* and version change only through
 * MigrationStateMachine (conditional updates), which is why they are not
 * fillable: a plain save() would be a read-then-write.
 */
#[Fillable(['project_id', 'connection_id'])]
class MigrationTarget extends Model
{
    use HasFactory;

    protected $attributes = [
        'state' => 'ready',
        'version' => 0,
    ];

    protected function casts(): array
    {
        return [
            'project_id' => 'integer',
            'connection_id' => 'integer',
            'state' => MigrationTargetState::class,
            'locked_reason' => MigrationLockReason::class,
            'active_run_id' => 'integer',
            'locked_step_id' => 'integer',
            'locked_at' => 'datetime',
            'version' => 'integer',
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

    public function activeRun(): BelongsTo
    {
        return $this->belongsTo(MigrationRun::class, 'active_run_id');
    }

    public function lockedStep(): BelongsTo
    {
        return $this->belongsTo(MigrationStep::class, 'locked_step_id');
    }

    public function isLocked(): bool
    {
        return $this->state === MigrationTargetState::Locked;
    }
}
