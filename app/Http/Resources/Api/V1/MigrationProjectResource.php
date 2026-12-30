<?php

namespace App\Http\Resources\Api\V1;

use App\Models\MigrationProject;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A migration project. The list carries the project itself; the detail adds its
 * targets and its migrations (without their scripts, which can be large and
 * are returned with a run, where they are reviewed).
 *
 * @mixin MigrationProject
 */
class MigrationProjectResource extends JsonResource
{
    private bool $detail = false;

    public function withDetail(): static
    {
        $this->detail = true;

        return $this;
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $data = [
            'id' => $this->id,
            'team_id' => $this->team_id,
            'name' => $this->name,
            'description' => $this->description,
            'created_at' => $this->created_at?->toIso8601String(),
            'web_url' => route('migrations.projects.show', $this->resource),
        ];

        if (! $this->detail) {
            return $data;
        }

        $targets = $this->resource->targets()->with('connection')->get()
            ->sortBy(fn ($target) => [$target->connection->name, $target->connection_id])
            ->values();

        // In the order they apply; drafts have no number yet and come last.
        $migrations = $this->resource->migrations()
            ->select(['id', 'project_id', 'sequence', 'title', 'status', 'tx_mode', 'timeout_seconds', 'published_at', 'withdrawn_at'])
            ->selectRaw("CASE WHEN down_sql IS NULL OR down_sql = '' THEN 0 ELSE 1 END AS has_down")
            ->orderByRaw('CASE WHEN sequence IS NULL THEN 1 ELSE 0 END')
            ->orderBy('sequence')
            ->orderBy('id')
            ->get();

        return $data + [
            'targets' => $targets->map(fn ($target) => (new MigrationTargetResource($target))->toArray($request))->all(),
            'migrations' => $migrations->map(fn ($migration) => (new ProjectMigrationResource($migration))->toArray($request))->all(),
        ];
    }
}
