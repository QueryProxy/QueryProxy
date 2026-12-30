<?php

namespace App\Models;

use App\Enums\MigrationStatementStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The record of one statement of a step: written as `started` before the
 * statement is sent to the target, so a crash leaves "recorded, outcome
 * unknown" and never "applied but unrecorded" (ADR-031).
 *
 * Rows are created by MigrationStateMachine::beginStatement().
 */
#[Fillable(['step_id', 'ordinal'])]
class MigrationStatementExecution extends Model
{
    use HasFactory;

    protected $attributes = [
        'status' => 'started',
    ];

    protected function casts(): array
    {
        return [
            'step_id' => 'integer',
            'ordinal' => 'integer',
            'status' => MigrationStatementStatus::class,
            'affected_rows' => 'integer',
            'duration_ms' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function step(): BelongsTo
    {
        return $this->belongsTo(MigrationStep::class, 'step_id');
    }
}
