<?php

namespace App\Models;

use App\Enums\MigrationStepStatus;
use App\Enums\MigrationTxMode;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One migration inside a run. The applied steps of a (project, connection)
 * pair that were not rolled back are its ledger (ADR-031).
 *
 * status and the execution columns change only through MigrationStateMachine.
 */
#[Fillable(['run_id', 'migration_id', 'sequence', 'checksum', 'tx_mode', 'timeout_seconds'])]
class MigrationStep extends Model
{
    use HasFactory;

    protected $attributes = [
        'status' => 'pending',
    ];

    protected function casts(): array
    {
        return [
            'run_id' => 'integer',
            'migration_id' => 'integer',
            'resolved_by' => 'integer',
            'sequence' => 'integer',
            'tx_mode' => MigrationTxMode::class,
            'status' => MigrationStepStatus::class,
            'backend_pid' => 'integer',
            'timeout_seconds' => 'integer',
            'lease_expires_at' => 'datetime',
            'heartbeat_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'rolled_back_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(MigrationRun::class, 'run_id');
    }

    public function migration(): BelongsTo
    {
        return $this->belongsTo(ProjectMigration::class, 'migration_id');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by')->withTrashed();
    }

    public function statements(): HasMany
    {
        return $this->hasMany(MigrationStatementExecution::class, 'step_id')->orderBy('ordinal');
    }
}
