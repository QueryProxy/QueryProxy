<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\MigrationProjectResource;
use App\Http\Resources\Api\V1\MigrationTargetResource;
use App\Models\MigrationProject;
use App\Services\Migrations\MigrationLedger;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * Migration projects and the state of their targets, read-only (ADR-031).
 * Migrations are written and published in the web UI only.
 */
class MigrationProjectController extends Controller
{
    /** Every project for an admin; otherwise those of the teams the token's owner belongs to. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();

        $projects = MigrationProject::query()
            ->when(! $user->isAdmin(), fn ($query) => $query->whereIn('team_id', $user->teams()->pluck('teams.id')))
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        return MigrationProjectResource::collection($projects);
    }

    public function show(Request $request, MigrationProject $migrationProject): MigrationProjectResource
    {
        Gate::forUser($request->user())->authorize('view', $migrationProject);

        return (new MigrationProjectResource($migrationProject))->withDetail();
    }

    /** What is applied to one target, what is pending there and whether it is locked. */
    public function target(Request $request, MigrationProject $migrationProject, int $connectionId, MigrationLedger $ledger): MigrationTargetResource
    {
        Gate::forUser($request->user())->authorize('view', $migrationProject);

        $target = $migrationProject->targets()->with(['connection', 'lockedStep'])->where('connection_id', $connectionId)->first();

        abort_if($target === null, 404, 'This connection is not a target of the project.');

        return (new MigrationTargetResource($target))->withLedger(
            $ledger->applied($target)->load('migration:id,title'),
            $ledger->pending($target),
        );
    }
}
