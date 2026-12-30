<?php

use App\Enums\MigrationRunKind;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationTargetState;
use App\Enums\ProjectMigrationStatus;
use App\Models\MigrationProject;
use App\Models\MigrationRun;
use App\Models\MigrationStep;
use App\Models\ProjectMigration;
use App\Models\User;
use App\Services\Api\TokenService;
use App\Services\Migrations\Contracts\DispatchesMigrationSteps;
use Illuminate\Support\Facades\Route;
use Tests\Support\ApiWorld;
use Tests\Support\MigrationLocks;
use Tests\Support\MigrationRunWorld;

beforeEach(fn () => config()->set('queryproxy.migrations.enabled', true));

/** @return array<string, string> the address of every migration endpoint of the world, by name */
function migrationUrls(MigrationRunWorld $world, ?MigrationRun $run = null): array
{
    $project = '/api/v1/migration-projects/'.$world->project->id;
    $target = $project.'/targets/'.$world->connection->id;
    $runUrl = '/api/v1/migration-runs/'.($run?->id ?? 1);

    return [
        'projects' => '/api/v1/migration-projects',
        'project' => $project,
        'target' => $target,
        'runs' => $target.'/runs',
        'run' => $runUrl,
        'approve' => $runUrl.'/approve',
        'reject' => $runUrl.'/reject',
    ];
}

/** @param  list<string>|null  $scopes */
function asMigrationUser(User $user, ?array $scopes = null)
{
    return ApiWorld::as(ApiWorld::token($user, $scopes));
}

test('every migration endpoint answers 404 while the feature is off', function () {
    $world = MigrationRunWorld::make();
    $run = $world->pendingRun();
    $urls = migrationUrls($world, $run);
    $token = ApiWorld::token($world->dba);

    config()->set('queryproxy.migrations.enabled', false);

    foreach (['projects', 'project', 'target', 'run'] as $name) {
        ApiWorld::as($token)->getJson($urls[$name])->assertNotFound();
    }

    ApiWorld::as($token)->postJson($urls['runs'], ['kind' => 'apply'])->assertNotFound();
    ApiWorld::as($token)->postJson($urls['approve'])->assertNotFound();
    ApiWorld::as($token)->postJson($urls['reject'], ['reason' => 'no'])->assertNotFound();

    expect($run->refresh()->status)->toBe(MigrationRunStatus::Pending)
        ->and(MigrationRun::count())->toBe(1);
});

test('a token without migrations:read reads nothing of the migrations', function () {
    $world = MigrationRunWorld::make();
    $urls = migrationUrls($world, $world->pendingRun());
    $scopes = array_values(array_diff(TokenService::scopes(), [TokenService::SCOPE_MIGRATIONS_READ]));
    $token = ApiWorld::token($world->dba, $scopes);

    foreach (['projects', 'project', 'target', 'run'] as $name) {
        ApiWorld::as($token)->getJson($urls[$name])->assertForbidden();
    }
});

test('a token without migrations:apply opens no run', function () {
    $world = MigrationRunWorld::make();
    $scopes = array_values(array_diff(TokenService::scopes(), [TokenService::SCOPE_MIGRATIONS_APPLY]));

    asMigrationUser($world->dba, $scopes)
        ->postJson(migrationUrls($world)['runs'], ['kind' => 'apply'])
        ->assertForbidden();

    expect(MigrationRun::count())->toBe(0);
});

test('a token without approvals:write decides no run', function () {
    $world = MigrationRunWorld::make();
    $run = $world->pendingRun();
    $urls = migrationUrls($world, $run);
    $scopes = array_values(array_diff(TokenService::scopes(), [TokenService::SCOPE_APPROVALS_WRITE]));
    $token = ApiWorld::token($world->dba, $scopes);

    ApiWorld::as($token)->postJson($urls['approve'])->assertForbidden();
    ApiWorld::as($token)->postJson($urls['reject'], ['reason' => 'no'])->assertForbidden();

    expect($run->refresh()->status)->toBe(MigrationRunStatus::Pending);
});

test('the project list holds the projects of the teams of the owner, and all of them for an admin', function () {
    $world = MigrationRunWorld::make();
    $other = MigrationProject::factory()->create();

    $own = asMigrationUser($world->reader, ['migrations:read'])
        ->getJson('/api/v1/migration-projects')
        ->assertOk();

    expect($own->json('data.*.id'))->toBe([$world->project->id])
        ->and($own->json('data.0.web_url'))->toBe(route('migrations.projects.show', $world->project));

    $all = asMigrationUser($world->admin)->getJson('/api/v1/migration-projects')->assertOk();

    expect($all->json('data.*.id'))->toEqualCanonicalizing([$world->project->id, $other->id]);
});

test('the project of another team cannot be read or applied to', function () {
    $world = MigrationRunWorld::make();
    $run = $world->pendingRun();
    $urls = migrationUrls($world, $run);
    $token = ApiWorld::token(MigrationRunWorld::make()->dba);

    foreach (['project', 'target', 'run'] as $name) {
        ApiWorld::as($token)->getJson($urls[$name])->assertForbidden();
    }

    ApiWorld::as($token)->postJson($urls['runs'], ['kind' => 'apply'])->assertForbidden();
    ApiWorld::as($token)->postJson($urls['approve'])->assertForbidden();
    ApiWorld::as($token)->postJson($urls['reject'], ['reason' => 'no'])->assertForbidden();

    expect($run->refresh()->status)->toBe(MigrationRunStatus::Pending);
});

test('a connection that is not a target of the project is not found', function () {
    $world = MigrationRunWorld::make();
    $foreign = MigrationRunWorld::make()->connection;
    $url = "/api/v1/migration-projects/{$world->project->id}/targets/{$foreign->id}";
    $token = ApiWorld::token($world->dba);

    ApiWorld::as($token)->getJson($url)->assertNotFound();
    ApiWorld::as($token)->postJson($url.'/runs', ['kind' => 'apply'])->assertNotFound();

    expect(MigrationRun::count())->toBe(0);
});

test('a project lists its targets and its migrations without their scripts', function () {
    $world = MigrationRunWorld::make(2);
    $draft = ProjectMigration::factory()->create(['project_id' => $world->project->id]);

    $data = asMigrationUser($world->auditor, ['migrations:read'])
        ->getJson(migrationUrls($world)['project'])
        ->assertOk()
        ->json('data');

    expect($data['targets'])->toHaveCount(1)
        ->and($data['targets'][0])->toMatchArray([
            'connection_id' => $world->connection->id,
            'connection_name' => $world->connection->name,
            'state' => 'ready',
        ])
        ->and(array_column($data['migrations'], 'id'))->toBe([$world->migrations[1]->id, $world->migrations[2]->id, $draft->id])
        ->and(array_column($data['migrations'], 'has_down'))->toBe([true, true, false])
        ->and($data['migrations'][0])->not->toHaveKeys(['up_sql', 'down_sql']);
});

test('a target shows what is applied and what is pending', function () {
    $world = MigrationRunWorld::make();
    MigrationLocks::applyThrough($world, 1);

    $data = asMigrationUser($world->reader, ['migrations:read'])
        ->getJson(migrationUrls($world)['target'])
        ->assertOk()
        ->json('data');

    expect($data['state'])->toBe('ready')
        ->and($data['locked_step'])->toBeNull()
        ->and(array_column($data['applied'], 'sequence'))->toBe([1])
        ->and($data['applied'][0]['title'])->toBe($world->migrations[1]->title)
        ->and($data['applied'][0]['applied_at'])->not->toBeNull()
        ->and(array_column($data['pending'], 'sequence'))->toBe([2, 3]);
});

test('a locked target says why and takes no run', function () {
    $world = MigrationRunWorld::make();
    [$failed] = MigrationLocks::lock($world, MigrationStepStatus::Unknown);
    $urls = migrationUrls($world);
    $token = ApiWorld::token($world->dba);

    $data = ApiWorld::as($token)->getJson($urls['target'])->assertOk()->json('data');

    expect($data['state'])->toBe('locked')
        ->and($data['locked_reason'])->toBe('failed')
        ->and($data['locked_step'])->toMatchArray(['run_id' => $failed->id, 'sequence' => 1, 'status' => 'unknown']);

    ApiWorld::as($token)->postJson($urls['runs'], ['kind' => 'apply'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('target');

    expect(MigrationRun::count())->toBe(1)
        ->and($world->target->refresh()->state)->toBe(MigrationTargetState::Locked);
});

test('a run requested through the API is pending and nothing is dispatched', function () {
    $world = MigrationRunWorld::make();

    $response = asMigrationUser($world->writer, ['migrations:apply'])
        ->postJson(migrationUrls($world)['runs'], ['kind' => 'apply', 'through_sequence' => 2, 'reason' => 'Release 12'])
        ->assertCreated();

    $run = MigrationRun::sole();

    $response->assertHeader('Location', route('api.v1.migrations.runs.show', $run));

    expect($response->json('data'))->toMatchArray([
        'id' => $run->id,
        'kind' => 'apply',
        'status' => 'pending',
        'from_sequence' => 1,
        'to_sequence' => 2,
        'requested_by' => $world->writer->id,
        'note' => 'Release 12',
        'steps' => [],
    ])
        ->and($response->json('data.migrations.*.sequence'))->toBe([1, 2])
        ->and($run->status)->toBe(MigrationRunStatus::Pending)
        ->and($world->dispatcher->dispatched)->toBe([])
        ->and($world->target->refresh()->active_run_id)->toBe($run->id);
});

test('a rollback of the migration applied last can be requested', function () {
    $world = MigrationRunWorld::make();
    MigrationLocks::applyThrough($world, 2);

    asMigrationUser($world->dba)
        ->postJson(migrationUrls($world)['runs'], ['kind' => 'rollback'])
        ->assertCreated()
        ->assertJsonPath('data.kind', 'rollback')
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.from_sequence', 2)
        ->assertJsonPath('data.to_sequence', 2);
});

test('a run the service or the validation refuses answers 422 and leaves no run', function (array $body, string $field) {
    $world = MigrationRunWorld::make();

    asMigrationUser($world->dba)
        ->postJson(migrationUrls($world)['runs'], $body)
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    expect(MigrationRun::count())->toBe(0);
})->with([
    'no kind' => [[], 'kind'],
    'a baseline' => [['kind' => 'baseline'], 'kind'],
    'an unknown migration' => [['kind' => 'apply', 'through_sequence' => 9], 'sequence'],
    'a range on a rollback' => [['kind' => 'rollback', 'through_sequence' => 1], 'through_sequence'],
    'nothing to roll back' => [['kind' => 'rollback'], 'migration'],
    'a note that is too long' => [['kind' => 'apply', 'reason' => str_repeat('a', 1001)], 'reason'],
    // The name the answer gives the end of the range; read as omitted, it would cover every pending migration.
    'an unknown field' => [['kind' => 'apply', 'to_sequence' => 1], 'to_sequence'],
    'an unknown field beside the known ones' => [['kind' => 'apply', 'through_sequence' => 1, 'reason' => 'r', 'force' => null], 'force'],
]);

test('the answer to an unknown field names it and the accepted ones, and reads the body only', function () {
    $world = MigrationRunWorld::make();
    $url = migrationUrls($world)['runs'];

    asMigrationUser($world->dba)->postJson($url, ['kind' => 'apply', 'to_sequence' => 1])
        ->assertUnprocessable()
        ->assertJsonPath('errors.to_sequence.0', 'Unknown field "to_sequence". This endpoint takes kind, through_sequence, reason.');

    // A form body is held to the same list.
    asMigrationUser($world->dba)->post($url, ['kind' => 'apply', 'to_sequence' => 1], ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('to_sequence');

    expect(MigrationRun::count())->toBe(0);

    asMigrationUser($world->dba)->postJson($url.'?trace=1', ['kind' => 'apply', 'through_sequence' => 1])->assertCreated();
});

test('a run is never read from the query string', function (string $query, array $body, string $field) {
    $world = MigrationRunWorld::make();

    asMigrationUser($world->dba)
        ->postJson(migrationUrls($world)['runs'].$query, $body)
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    expect(MigrationRun::count())->toBe(0);
})->with([
    'everything in the query, a misspelled range included' => ['?kind=apply&to_sequence=1', [], 'kind'],
    'everything in the query' => ['?kind=apply', [], 'kind'],
    'the range in the query beside a body' => ['?through_sequence=1', ['kind' => 'apply'], 'through_sequence'],
]);

test('only who may request a run in the web UI may request one here', function (string $role) {
    $world = MigrationRunWorld::make();

    asMigrationUser($world->{$role})
        ->postJson(migrationUrls($world)['runs'], ['kind' => 'apply'])
        ->assertForbidden();

    expect(MigrationRun::count())->toBe(0);
})->with(['a developer with a read grant' => 'reader', 'an auditor' => 'auditor']);

test('a run shows the scripts as written to who writes them and redacted to an auditor', function () {
    $world = MigrationRunWorld::make(1);
    $world->migrations[1]->forceFill([
        'up_sql' => "UPDATE users SET email = 'jane@example.com' WHERE id = 4711",
        'down_sql' => "UPDATE users SET email = 'old@example.com' WHERE id = 4711",
    ])->save();
    $url = migrationUrls($world, $world->pendingRun())['run'];

    $written = asMigrationUser($world->dba)->getJson($url)->assertOk()->json('data.migrations.0');

    expect($written['up_sql'])->toContain('jane@example.com')
        ->and($written['down_sql'])->toContain('old@example.com')
        ->and($written['up_sql_redacted'])->toBeNull()
        ->and($written['down_sql_redacted'])->toBeNull();

    $response = asMigrationUser($world->auditor, ['migrations:read'])->getJson($url)->assertOk();
    $redacted = $response->json('data.migrations.0');

    expect($redacted['up_sql'])->toBeNull()
        ->and($redacted['down_sql'])->toBeNull()
        ->and($redacted['up_sql_redacted'])->toContain('UPDATE users')->toContain('?')
        ->and($redacted['down_sql_redacted'])->toContain('?')
        ->and($response->getContent())->not->toContain('example.com')->not->toContain('4711');
});

test('a dba approves a run, which queues it with one step per migration', function () {
    $world = MigrationRunWorld::make();
    $run = $world->pendingRun(from: 1, to: 2);
    $token = ApiWorld::token($world->dba, ['approvals:write']);
    $urls = migrationUrls($world, $run);

    $data = ApiWorld::as($token)->postJson($urls['approve'])->assertOk()->json('data');

    expect($data['status'])->toBe('queued')
        ->and($data['reviewed_by'])->toBe($world->dba->id)
        ->and($data['review_channel'])->toBe('api')
        ->and(array_column($data['steps'], 'sequence'))->toBe([1, 2])
        ->and(array_column($data['steps'], 'status'))->toBe(['pending', 'pending'])
        ->and(array_column($data['migrations'], 'sequence'))->toBe([1, 2])
        ->and($world->dispatcher->dispatched)->toHaveCount(1);

    ApiWorld::as($token)->postJson($urls['approve'])->assertConflict();
    ApiWorld::as($token)->postJson($urls['reject'], ['reason' => 'late'])->assertConflict();

    expect($world->dispatcher->dispatched)->toHaveCount(1);
});

test('a dba rejects a run with a reason, which frees the target', function () {
    $world = MigrationRunWorld::make();
    $run = $world->pendingRun();
    $token = ApiWorld::token($world->dba);
    $url = migrationUrls($world, $run)['reject'];

    ApiWorld::as($token)->postJson($url)->assertUnprocessable()->assertJsonValidationErrors('reason');

    ApiWorld::as($token)->postJson($url, ['reason' => 'Wrong week'])
        ->assertOk()
        ->assertJsonPath('data.status', 'rejected')
        ->assertJsonPath('data.rejection_reason', 'Wrong week')
        ->assertJsonPath('data.review_channel', 'api');

    expect($world->target->refresh()->active_run_id)->toBeNull()
        ->and($world->dispatcher->dispatched)->toBe([]);
});

test('a run that was never approved still lists what it covered after a withdrawal', function () {
    $world = MigrationRunWorld::make();
    $run = $world->pendingRun(from: 1, to: 2);
    $run->forceFill(['status' => MigrationRunStatus::Cancelled, 'created_at' => now()->subHour()])->save();
    $world->migrations[2]->forceFill(['status' => ProjectMigrationStatus::Withdrawn, 'withdrawn_at' => now()])->save();

    asMigrationUser($world->dba)
        ->getJson(migrationUrls($world, $run)['run'])
        ->assertOk()
        ->assertJsonPath('data.migrations.*.sequence', [1, 2]);
});

test('a migration withdrawn before the run was requested is not part of it', function () {
    $world = MigrationRunWorld::make();
    $world->migrations[2]->forceFill(['status' => ProjectMigrationStatus::Withdrawn, 'withdrawn_at' => now()->subHour()])->save();
    $run = $world->pendingRun(from: 1, to: 3);

    asMigrationUser($world->dba)
        ->getJson(migrationUrls($world, $run)['run'])
        ->assertOk()
        ->assertJsonPath('data.migrations.*.sequence', [1, 3]);
});

test('a token cannot approve its owner\'s own run', function () {
    $world = MigrationRunWorld::make();
    $run = $world->pendingRun($world->dba);

    asMigrationUser($world->dba)->postJson(migrationUrls($world, $run)['approve'])->assertForbidden();

    expect($run->refresh()->status)->toBe(MigrationRunStatus::Pending)
        ->and($world->dispatcher->dispatched)->toBe([]);
});

test('an approval that would be an override is refused with the web address', function (bool $ownRun) {
    $world = MigrationRunWorld::make();
    $run = $world->pendingRun($ownRun ? $world->admin : $world->writer);

    $response = asMigrationUser($world->admin)
        ->postJson(migrationUrls($world, $run)['approve'])
        ->assertForbidden();

    $form = Route::has('migrations.runs.override')
        ? route('migrations.runs.override', $run)
        : route('migrations.projects.show', $run->project_id);

    expect($response->json('override_url'))->toBe($form)
        ->and($run->refresh()->status)->toBe(MigrationRunStatus::Pending)
        ->and($world->dispatcher->dispatched)->toBe([]);
})->with(['an admin who is not a dba of the team' => false, 'an admin on their own run' => true]);

test('a developer decides no run', function () {
    $world = MigrationRunWorld::make();
    $run = $world->pendingRun(kind: MigrationRunKind::Apply);
    $urls = migrationUrls($world, $run);
    $token = ApiWorld::token($world->reader);

    ApiWorld::as($token)->postJson($urls['approve'])->assertForbidden();
    ApiWorld::as($token)->postJson($urls['reject'], ['reason' => 'no'])->assertForbidden();

    expect($run->refresh()->status)->toBe(MigrationRunStatus::Pending);
});

/** Migration 1 gets scripts with literal values, so that a leak shows in the answer. */
function writeSecretScripts(MigrationRunWorld $world): void
{
    $world->migrations[1]->forceFill([
        'up_sql' => "UPDATE users SET email = 'jane@example.com' WHERE id = 4711",
        'down_sql' => "UPDATE users SET email = 'old@example.com' WHERE id = 4711",
    ])->save();
}

test('a token without migrations:read gets no script from a run it requests or decides', function (string $scope, string $action) {
    $world = MigrationRunWorld::make(1);
    writeSecretScripts($world);
    $run = $action === 'runs' ? null : $world->pendingRun();
    $body = ['runs' => ['kind' => 'apply'], 'approve' => [], 'reject' => ['reason' => 'no']][$action];

    $response = asMigrationUser($world->dba, [$scope])
        ->postJson(migrationUrls($world, $run)[$action], $body)
        ->assertSuccessful();

    expect($response->json('data.migrations.0'))->toMatchArray([
        'sequence' => 1,
        'up_sql' => null,
        'down_sql' => null,
        'up_sql_redacted' => null,
        'down_sql_redacted' => null,
    ])
        ->and($response->getContent())->not->toContain('UPDATE users')->not->toContain('example.com');
})->with([
    'requesting with migrations:apply' => [TokenService::SCOPE_MIGRATIONS_APPLY, 'runs'],
    'approving with approvals:write' => [TokenService::SCOPE_APPROVALS_WRITE, 'approve'],
    'rejecting with approvals:write' => [TokenService::SCOPE_APPROVALS_WRITE, 'reject'],
]);

test('a decision answered with migrations:read carries the scripts', function () {
    $world = MigrationRunWorld::make(1);
    writeSecretScripts($world);
    $run = $world->pendingRun();

    $response = asMigrationUser($world->dba, ['approvals:write', 'migrations:read'])
        ->postJson(migrationUrls($world, $run)['approve'])
        ->assertOk();

    expect($response->json('data.migrations.0.up_sql'))->toContain('jane@example.com');
});

test('an error message, which may quote the script, needs migrations:read too', function (array $scopes, ?string $shown) {
    $world = MigrationRunWorld::make(1);
    $run = $world->pendingRun();

    // A worker that already failed the step when the approval is answered.
    app()->instance(DispatchesMigrationSteps::class, new class implements DispatchesMigrationSteps
    {
        public function dispatchStep(MigrationStep $step): void
        {
            $step->forceFill(['error_message' => 'syntax error at LINE 1'])->save();
        }
    });

    asMigrationUser($world->dba, $scopes)
        ->postJson(migrationUrls($world, $run)['approve'])
        ->assertOk()
        ->assertJsonPath('data.steps.0.error_message', $shown);
})->with([
    'without it' => [['approvals:write'], null],
    'with it' => [['approvals:write', 'migrations:read'], 'syntax error at LINE 1'],
]);

test('a token opens no web page, the approval list included', function (string $path) {
    $world = MigrationRunWorld::make();
    $world->pendingRun();

    ApiWorld::as(ApiWorld::token($world->dba))->get($path)->assertRedirect(route('login'));
})->with(['/approvals', '/migrations']);

test('a rollback run states the transaction mode of the down script', function () {
    $world = MigrationRunWorld::make(1);
    $world->connection->forceFill(['driver' => 'pgsql'])->save();
    $world->migrations[1]->forceFill(['down_sql' => 'DROP INDEX CONCURRENTLY i1'])->save();
    MigrationLocks::applyThrough($world, 1);
    $token = ApiWorld::token($world->dba);

    $created = ApiWorld::as($token)->postJson(migrationUrls($world)['runs'], ['kind' => 'rollback'])
        ->assertCreated()
        ->assertJsonPath('data.migrations.0.tx_mode', 'non_transactional');

    // Once it has steps as well.
    ApiWorld::as(ApiWorld::token($world->otherDba))
        ->postJson('/api/v1/migration-runs/'.$created->json('data.id').'/approve')
        ->assertOk()
        ->assertJsonPath('data.migrations.0.tx_mode', 'non_transactional');

    // The project states the mode the migration is applied in.
    ApiWorld::as($token)->getJson(migrationUrls($world)['project'])
        ->assertOk()
        ->assertJsonPath('data.migrations.0.tx_mode', 'transactional');
});

test('an id too large for the database is not found', function (string $path, ?array $body) {
    $world = MigrationRunWorld::make();
    $url = str_replace(['{project}', '{huge}'], [(string) $world->project->id, '99999999999999999999'], $path);
    $request = asMigrationUser($world->dba);

    ($body === null ? $request->getJson($url) : $request->postJson($url, $body))->assertNotFound();
})->with([
    'target connection' => ['/api/v1/migration-projects/{project}/targets/{huge}', null],
    'run connection' => ['/api/v1/migration-projects/{project}/targets/{huge}/runs', ['kind' => 'apply']],
    'project' => ['/api/v1/migration-projects/{huge}', null],
    'run' => ['/api/v1/migration-runs/{huge}', null],
    'approval' => ['/api/v1/migration-runs/{huge}/approve', []],
]);
