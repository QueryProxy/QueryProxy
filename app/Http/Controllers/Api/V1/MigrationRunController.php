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
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Requesting and reading migration runs (ADR-031). A run requested here goes
 * through MigrationRunService like one requested in the web UI: it lands as
 * `pending` and nothing runs until it is approved (ADR-010).
 */
class MigrationRunController extends Controller
{
    /** The body fields a run request takes. */
    private const RUN_FIELDS = ['kind', 'through_sequence', 'reason'];

    public function store(Request $request, MigrationProject $migrationProject, int $connectionId, MigrationRunService $runs): JsonResponse
    {
        $user = $request->user();

        Gate::forUser($user)->authorize('view', $migrationProject);

        $target = $migrationProject->targets()->where('connection_id', $connectionId)->first();

        abort_if($target === null, 404, 'This connection is not a target of the project.');

        $this->refuseUnknownFields($request);

        // The body only: $request->validate() would take the fields from the query string too.
        $data = Validator::make($request->post(), [
            // A baseline marks migrations as applied by hand and is a web-only action.
            'kind' => ['required', Rule::in([MigrationRunKind::Apply->value, MigrationRunKind::Rollback->value])],
            'through_sequence' => ['nullable', 'integer', 'min:1', 'prohibited_if:kind,'.MigrationRunKind::Rollback->value],
            'reason' => ['nullable', 'string', 'max:'.MigrationRunService::MAX_NOTE_LENGTH],
        ])->validate();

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

    /**
     * A misspelled or misplaced field must not be read as an omitted one:
     * `to_sequence`, as the answer names the range, or a `through_sequence`
     * sent in the query string would ask for every pending migration.
     *
     * @throws ValidationException
     */
    private function refuseUnknownFields(Request $request): void
    {
        $sent = array_keys($request->post() + $request->allFiles());
        $unknown = array_diff(array_map('strval', $sent), self::RUN_FIELDS);
        $misplaced = array_intersect(self::RUN_FIELDS, array_keys($request->query()));

        $messages = [];

        foreach ($misplaced as $field) {
            $messages[$field] = sprintf('Send "%s" in the request body; the query string is not read.', $field);
        }

        foreach ($unknown as $field) {
            $messages[$field] = sprintf('Unknown field "%s". This endpoint takes %s.', $field, implode(', ', self::RUN_FIELDS));
        }

        if ($messages !== []) {
            throw ValidationException::withMessages($messages);
        }
    }

    public function show(Request $request, MigrationRun $migrationRun): MigrationRunResource
    {
        Gate::forUser($request->user())->authorize('view', $migrationRun);

        return new MigrationRunResource($migrationRun);
    }
}
