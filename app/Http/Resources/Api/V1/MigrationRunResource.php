<?php

namespace App\Http\Resources\Api\V1;

use App\Enums\MigrationRunKind;
use App\Enums\ProjectMigrationStatus;
use App\Models\MigrationRun;
use App\Models\MigrationStep;
use App\Models\ProjectMigration;
use App\Services\Api\TokenService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;

/**
 * A migration run with the migrations it covers, scripts included, so that a
 * reviewer sees what they decide on, and the outcome of each step once it was
 * approved. The same answer goes to tokens that may only request or decide:
 * without `migrations:read` it carries no script and no error message (which
 * can quote one).
 *
 * @mixin MigrationRun
 */
class MigrationRunResource extends JsonResource
{
    /** The run page of the web UI; the project page on an installation whose routes have none. */
    public static function webUrl(MigrationRun $run): string
    {
        return Route::has('migrations.runs.show')
            ? route('migrations.runs.show', $run)
            : route('migrations.projects.show', $run->project_id);
    }

    /** The web form that approves an override with its reason; the run page on an installation without that route. */
    public static function overrideUrl(MigrationRun $run): string
    {
        return Route::has('migrations.runs.override')
            ? route('migrations.runs.override', $run)
            : self::webUrl($run);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $steps = $this->resource->steps()->with('migration')->get();
        $driver = $this->resource->connection->driver;
        $project = $this->resource->project;
        $reads = $request->user()?->tokenCan(TokenService::SCOPE_MIGRATIONS_READ) === true;

        $migrations = $this->covered($steps)->map(function (ProjectMigration $migration) use ($request, $driver, $project) {
            // The policy of each migration asks its project for the team.
            $migration->setRelation('project', $project);

            $resource = (new ProjectMigrationResource($migration))->withScripts($driver);

            return ($this->kind === MigrationRunKind::Rollback ? $resource->asRollback($driver) : $resource)->toArray($request);
        });

        return [
            'id' => $this->id,
            'project_id' => $this->project_id,
            'connection_id' => $this->connection_id,
            'kind' => $this->kind->value,
            'status' => $this->status->value,
            'from_sequence' => $this->from_sequence,
            'to_sequence' => $this->to_sequence,
            'retry_of_run_id' => $this->retry_of_run_id,
            'requested_by' => $this->requested_by,
            'note' => $this->note,
            'created_at' => $this->created_at?->toIso8601String(),
            'reviewed_by' => $this->reviewed_by,
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'review_channel' => $this->review_channel,
            'rejection_reason' => $this->rejection_reason,
            'stop_requested_at' => $this->stop_requested_at?->toIso8601String(),
            'stop_mode' => $this->stop_mode?->value,
            'started_at' => $this->started_at?->toIso8601String(),
            'finished_at' => $this->finished_at?->toIso8601String(),
            'migrations' => $migrations->values()->all(),
            'steps' => $steps->map(fn (MigrationStep $step) => [
                'migration_id' => $step->migration_id,
                'sequence' => $step->sequence,
                'status' => $step->status->value,
                // Stored without the statement text, redacted and masked (ErrorMessageSanitizer); it can name a value the database names.
                'error_message' => $reads ? $step->error_message : null,
                'started_at' => $step->started_at?->toIso8601String(),
                'finished_at' => $step->finished_at?->toIso8601String(),
                'rolled_back_at' => $step->rolled_back_at?->toIso8601String(),
            ])->values()->all(),
            'web_url' => self::webUrl($this->resource),
        ];
    }

    /**
     * The migrations of the run. Its steps name them once it was approved;
     * before that (or when it never was) they are those of its range that were
     * published when it was requested.
     *
     * @param  Collection<int, MigrationStep>  $steps
     * @return Collection<int, ProjectMigration>
     */
    private function covered(Collection $steps): Collection
    {
        if ($steps->isNotEmpty()) {
            return $steps->map(fn (MigrationStep $step) => $step->migration);
        }

        return ProjectMigration::query()
            ->where('project_id', $this->project_id)
            ->whereBetween('sequence', [$this->from_sequence, $this->to_sequence])
            ->where(fn (Builder $query) => $query
                ->where('status', ProjectMigrationStatus::Published)
                ->orWhere('withdrawn_at', '>', $this->resource->created_at))
            ->orderBy('sequence')
            ->get();
    }
}
