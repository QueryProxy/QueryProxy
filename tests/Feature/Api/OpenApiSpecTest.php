<?php

use App\Enums\DbDriver;
use App\Enums\MigrationLockReason;
use App\Enums\MigrationRunKind;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationStopMode;
use App\Enums\MigrationTargetState;
use App\Enums\MigrationTxMode;
use App\Enums\ProjectMigrationStatus;
use App\Enums\QueryRequestStatus;
use App\Http\Resources\Api\V1\ConnectionResource;
use App\Http\Resources\Api\V1\QueryRequestResource;
use App\Services\Api\TokenService;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\ApiWorld;
use Tests\Support\MigrationLocks;
use Tests\Support\MigrationRunWorld;

function openApiSpec(): array
{
    return Yaml::parseFile(base_path('docs/openapi.yaml'));
}

/** "POST /api/v1/requests/{}" for every operation of the spec. */
function specOperations(): array
{
    $operations = [];

    foreach (openApiSpec()['paths'] as $path => $item) {
        foreach (array_intersect_key($item, array_flip(['get', 'post', 'put', 'patch', 'delete'])) as $method => $operation) {
            $operations[strtoupper($method).' '.preg_replace('/\{[^}]+\}/', '{}', $path)] = $operation;
        }
    }

    return $operations;
}

/** @return array<string, LaravelRoute> the same keys, for the /api/v1 routes */
function apiRoutes(): array
{
    $routes = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/v1/')) {
            continue;
        }

        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $routes[$method.' '.preg_replace('/\{[^}]+\}/', '{}', '/'.$route->uri())] = $route;
        }
    }

    return $routes;
}

/** @return array{all: list<string>, any: list<string>} */
function routeScopes(LaravelRoute $route): array
{
    $scopes = ['all' => [], 'any' => []];

    foreach ($route->gatherMiddleware() as $middleware) {
        if (! is_string($middleware)) {
            continue;
        }

        if (str_starts_with($middleware, 'abilities:')) {
            $scopes['all'] = explode(',', substr($middleware, strlen('abilities:')));
        } elseif (str_starts_with($middleware, 'ability:')) {
            $scopes['any'] = explode(',', substr($middleware, strlen('ability:')));
        }
    }

    return $scopes;
}

test('the specification is OpenAPI 3.1 and has the bearer scheme', function () {
    $spec = openApiSpec();

    expect($spec['openapi'])->toStartWith('3.1.')
        ->and($spec['components']['securitySchemes']['bearerAuth'])->toMatchArray(['type' => 'http', 'scheme' => 'bearer'])
        ->and($spec['security'])->toBe([['bearerAuth' => []]]);
});

test('the specification describes exactly the /api/v1 routes', function () {
    expect(array_keys(specOperations()))->toEqualCanonicalizing(array_keys(apiRoutes()));
});

test('every operation requires the scopes its route enforces', function () {
    $routes = apiRoutes();

    foreach (specOperations() as $key => $operation) {
        $scopes = routeScopes($routes[$key]);

        expect($operation['x-scopes-all'] ?? [])->toEqualCanonicalizing($scopes['all'], $key)
            ->and($operation['x-scopes-any'] ?? [])->toEqualCanonicalizing($scopes['any'], $key)
            ->and(array_merge($scopes['all'], $scopes['any']))->not->toBe([], "$key has no scope middleware");
    }
});

test('the scopes in the specification are exactly the scopes a token can carry', function () {
    $used = [];

    foreach (specOperations() as $operation) {
        $used = array_merge($used, $operation['x-scopes-all'] ?? [], $operation['x-scopes-any'] ?? []);
    }

    expect(array_values(array_unique($used)))->toEqualCanonicalizing(TokenService::scopes());
});

test('every operation documents the authentication, authorization and rate limit answers', function () {
    foreach (specOperations() as $key => $operation) {
        // YAML turns the numeric response codes into integer keys.
        expect(array_map('strval', array_keys($operation['responses'])))->toContain('401', '403', '429');
        expect($operation)->toHaveKey('operationId');
    }
});

test('the request schema lists exactly the fields the resource returns', function () {
    $world = ApiWorld::make();
    $request = $world->pendingRequest($world->developer);
    $http = Request::create('/api/v1/requests/'.$request->id);
    $http->setUserResolver(fn () => $world->developer);

    $schema = openApiSpec()['components']['schemas']['QueryRequest'];
    $returned = array_keys((new QueryRequestResource($request))->toArray($http));

    expect($returned)->toEqualCanonicalizing(array_keys($schema['properties']))
        ->and($schema['required'])->toEqualCanonicalizing(array_keys($schema['properties']));

    $result = (new QueryRequestResource($request))->toArray($http)['result'];

    expect(array_keys($result))->toEqualCanonicalizing(array_keys($schema['properties']['result']['properties']));
});

test('the connection schema lists exactly the fields the resource returns', function () {
    $world = ApiWorld::make();
    $http = Request::create('/api/v1/connections');

    $schema = openApiSpec()['components']['schemas']['Connection'];

    expect(array_keys((new ConnectionResource($world->connection))->toArray($http)))->toEqualCanonicalizing(array_keys($schema['properties']))
        ->and($schema['required'])->toEqualCanonicalizing(array_keys($schema['properties']));
});

test('the submit schema accepts the fields the controller validates', function () {
    $schema = openApiSpec()['components']['schemas']['SubmitRequest'];

    expect(array_keys($schema['properties']))->toEqualCanonicalizing(['connection_id', 'sql', 'title', 'reason'])
        ->and($schema['required'])->toEqualCanonicalizing(['connection_id', 'sql']);
});

test('the status enum of the specification is the status enum of the application', function () {
    $enum = openApiSpec()['components']['schemas']['QueryRequest']['properties']['status']['enum'];

    expect($enum)->toEqualCanonicalizing(array_column(QueryRequestStatus::cases(), 'value'));
});

/** The properties and required fields of a schema, those of its `allOf` parts included. */
function schemaFields(array $schema): array
{
    $fields = ['properties' => [], 'required' => []];

    foreach ($schema['allOf'] ?? [$schema] as $part) {
        if (isset($part['$ref'])) {
            $part = openApiSpec()['components']['schemas'][basename($part['$ref'])];
        }

        $part = isset($part['allOf']) ? schemaFields($part) : $part;
        $fields['properties'] += $part['properties'];
        $fields['required'] = array_merge($fields['required'], $part['required']);
    }

    return $fields;
}

/** The value has exactly the fields of the schema, all of them required. */
function expectShape(array $value, array $schema): void
{
    $fields = schemaFields($schema);

    expect(array_keys($value))->toEqualCanonicalizing(array_keys($fields['properties']))
        ->and($fields['required'])->toEqualCanonicalizing(array_keys($fields['properties']));
}

test('the only operations on migrations that change anything request a run or decide on one', function () {
    $writes = array_filter(
        array_keys(apiRoutes()),
        fn (string $key) => str_contains($key, '/migration') && ! str_starts_with($key, 'GET '),
    );

    expect(array_values($writes))->toEqualCanonicalizing([
        'POST /api/v1/migration-projects/{}/targets/{}/runs',
        'POST /api/v1/migration-runs/{}/approve',
        'POST /api/v1/migration-runs/{}/reject',
    ]);
});

test('the migration schemas list exactly the fields the resources return', function () {
    config()->set('queryproxy.migrations.enabled', true);
    $world = MigrationRunWorld::make();
    [$failed] = MigrationLocks::lock($world, MigrationStepStatus::Partial);
    MigrationLocks::applyThrough(MigrationRunWorld::make(), 1);
    $token = ApiWorld::token($world->dba);
    $schemas = openApiSpec()['components']['schemas'];
    $project = '/api/v1/migration-projects/'.$world->project->id;

    $list = ApiWorld::as($token)->getJson('/api/v1/migration-projects')->assertOk()->json('data');
    expectShape($list[0], $schemas['MigrationProject']);

    $detail = ApiWorld::as($token)->getJson($project)->assertOk()->json('data');
    expectShape($detail, $schemas['MigrationProjectDetail']);
    expectShape($detail['targets'][0], $schemas['MigrationTarget']);
    expectShape($detail['migrations'][0], $schemas['ProjectMigration']);

    $target = ApiWorld::as($token)->getJson($project.'/targets/'.$world->connection->id)->assertOk()->json('data');
    $targetFields = schemaFields($schemas['MigrationTargetStatus']);
    expectShape($target, $schemas['MigrationTargetStatus']);
    expectShape($target['locked_step'], $targetFields['properties']['locked_step']);
    expectShape($target['pending'][0], $targetFields['properties']['pending']['items']);

    $run = ApiWorld::as($token)->getJson('/api/v1/migration-runs/'.$failed->id)->assertOk()->json('data');
    expectShape($run, $schemas['MigrationRun']);
    expectShape($run['migrations'][0], $schemas['ProjectMigrationScripts']);
    expectShape($run['steps'][0], $schemas['MigrationRun']['properties']['steps']['items']);

    $applied = MigrationRunWorld::make();
    MigrationLocks::applyThrough($applied, 1);
    $ledger = ApiWorld::as(ApiWorld::token($applied->dba))
        ->getJson("/api/v1/migration-projects/{$applied->project->id}/targets/{$applied->connection->id}")
        ->assertOk()
        ->json('data.applied');
    expectShape($ledger[0], $targetFields['properties']['applied']['items']);
});

test('the run request schema lists the fields the controller validates', function () {
    $schema = openApiSpec()['components']['schemas']['CreateMigrationRun'];

    expect(array_keys($schema['properties']))->toEqualCanonicalizing(['kind', 'through_sequence', 'reason'])
        ->and($schema['required'])->toBe(['kind']);
});

test('the migration enums of the specification are those of the application', function () {
    $schemas = openApiSpec()['components']['schemas'];
    // A nullable enum lists null as well.
    $values = fn (array $property) => array_values(array_filter($property['enum'], is_string(...)));
    $run = $schemas['MigrationRun']['properties'];
    $target = $schemas['MigrationTarget']['properties'];
    $migration = $schemas['ProjectMigration']['properties'];

    expect($values($run['status']))->toEqualCanonicalizing(array_column(MigrationRunStatus::cases(), 'value'))
        ->and($values($run['kind']))->toEqualCanonicalizing(array_column(MigrationRunKind::cases(), 'value'))
        ->and($values($run['stop_mode']))->toEqualCanonicalizing(array_column(MigrationStopMode::cases(), 'value'))
        ->and($values($run['steps']['items']['properties']['status']))->toEqualCanonicalizing(array_column(MigrationStepStatus::cases(), 'value'))
        ->and($values($target['driver']))->toEqualCanonicalizing(array_column(DbDriver::cases(), 'value'))
        ->and($values($target['state']))->toEqualCanonicalizing(array_column(MigrationTargetState::cases(), 'value'))
        ->and($values($target['locked_reason']))->toEqualCanonicalizing(array_column(MigrationLockReason::cases(), 'value'))
        ->and($values($migration['status']))->toEqualCanonicalizing(array_column(ProjectMigrationStatus::cases(), 'value'))
        ->and($values($migration['tx_mode']))->toEqualCanonicalizing(array_column(MigrationTxMode::cases(), 'value'));
});
