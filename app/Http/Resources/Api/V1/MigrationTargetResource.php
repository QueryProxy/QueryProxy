<?php

namespace App\Http\Resources\Api\V1;

use App\Models\MigrationStep;
use App\Models\MigrationTarget;
use App\Models\ProjectMigration;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One target of a project: its state and lock, and, with the ledger, what is
 * applied and what is pending there. Of the connection only what the
 * connection list shows too: no host and no credential.
 *
 * @mixin MigrationTarget
 */
class MigrationTargetResource extends JsonResource
{
    /** @var Collection<int, MigrationStep>|null */
    private ?Collection $applied = null;

    /** @var Collection<int, ProjectMigration>|null */
    private ?Collection $pending = null;

    /**
     * @param  Collection<int, MigrationStep>  $applied  the ledger steps, with their migration
     * @param  Collection<int, ProjectMigration>  $pending
     */
    public function withLedger(Collection $applied, Collection $pending): static
    {
        $this->applied = $applied;
        $this->pending = $pending;

        return $this;
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $data = [
            'connection_id' => $this->connection_id,
            'connection_name' => $this->connection->name,
            'driver' => $this->connection->driver->value,
            'state' => $this->state->value,
            'active_run_id' => $this->active_run_id,
            'locked_reason' => $this->locked_reason?->value,
            'locked_at' => $this->locked_at?->toIso8601String(),
        ];

        if ($this->applied === null) {
            return $data;
        }

        $locked = $this->lockedStep;

        return $data + [
            'project_id' => $this->project_id,
            'locked_step' => $locked === null ? null : [
                'run_id' => $locked->run_id,
                'migration_id' => $locked->migration_id,
                'sequence' => $locked->sequence,
                'status' => $locked->status->value,
                // Stored redacted and masked (ErrorMessageSanitizer).
                'error_message' => $locked->error_message,
            ],
            'applied' => $this->applied->map(fn (MigrationStep $step) => [
                'migration_id' => $step->migration_id,
                'sequence' => $step->sequence,
                'title' => $step->migration->title,
                'run_id' => $step->run_id,
                'status' => $step->status->value,
                'applied_at' => ($step->resolved_at ?? $step->finished_at)?->toIso8601String(),
            ])->values()->all(),
            'pending' => $this->pending->map(fn (ProjectMigration $migration) => [
                'migration_id' => $migration->id,
                'sequence' => $migration->sequence,
                'title' => $migration->title,
                'tx_mode' => $migration->tx_mode?->value,
            ])->values()->all(),
        ];
    }
}
