<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\MigrationRunKind;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\MigrationRunResource;
use App\Models\MigrationProject;
use App\Models\MigrationRun;
use App\Services\Migrations\MigrationRunService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Requesting and reading migration runs (ADR-031). A run requested here goes
 * through MigrationRunService like one requested in the web UI: it lands as
 * `pending` and nothing runs until it is approved (ADR-010).
 */
class MigrationRunController extends Controller
{
    public function store(Request $request, MigrationProject $migrationProject, int $connectionId, MigrationRunService $runs): JsonResponse
    {
        $user = $request->user();

        Gate::forUser($user)->authorize('view', $migrationProject);

        $target = $migrationProject->targets()->where('connection_id', $connectionId)->first();

        abort_if($target === null, 404, 'This connection is not a target of the project.');

        $data = $request->validate([
            // A baseline marks migrations as applied by hand and is a web-only action.
            'kind' => ['required', Rule::in([MigrationRunKind::Apply->value, MigrationRunKind::Rollback->value])],
            'through_sequence' => ['nullable', 'integer', 'min:1', 'prohibited_if:kind,'.MigrationRunKind::Rollback->value],
            'reason' => ['nullable', 'string', 'max:'.MigrationRunService::MAX_NOTE_LENGTH],
        ]);

        $run = MigrationRunKind::from($data['kind']) === MigrationRunKind::Rollback
            ? $runs->requestRollback($target, $user, $data['reason'] ?? null)
            : $runs->requestApply(
                $target,
                $user,
                isset($data['through_sequence']) ? (int) $data['through_sequence'] : null,
                $data['reason'] ?? null,
            );

        return (new MigrationRunResource($run))
            ->response()
            ->setStatusCode(201)
            ->header('Location', route('api.v1.migrations.runs.show', $run));
    }

    public function show(Request $request, MigrationRun $migrationRun): MigrationRunResource
    {
        Gate::forUser($request->user())->authorize('view', $migrationRun);

        return new MigrationRunResource($migrationRun);
    }
}
