<?php

/*
 * pdo_sqlsrv returns integer and bit columns as strings, SQLite, MySQL and
 * PostgreSQL as numbers. Eloquent casts only the primary key on its own, so
 * on a SQL Server application database an uncast `user_id` is "7" and
 * `$request->user_id === $user->id` is false: the requester is a stranger to
 * their own request and the self-review block does not hold.
 *
 * ATTR_STRINGIFY_FETCHES makes the SQLite test database answer the same way,
 * so this runs without SQL Server. The real driver is covered by the
 * live-appdb tests.
 */

use App\Enums\GrantAccessLevel;
use App\Enums\MigrationRunKind;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStepStatus;
use App\Models\MigrationRun;
use App\Models\MigrationStep;
use App\Models\QueryRequest;
use App\Models\User;
use App\Services\Approvals\MigrationRunApprovalService;
use App\Services\Connections\GrantService;
use App\Services\Migrations\MigrationRunService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Tests\Support\MigrationRunWorld;

test('every integer and boolean column of every model is cast', function () {
    $uncast = [];

    foreach (glob(app_path('Models/*.php')) as $file) {
        /** @var Model $model */
        $model = new ('App\\Models\\'.basename($file, '.php'));
        $casts = $model->getCasts();

        foreach (Schema::getColumns($model->getTable()) as $column) {
            // SQLite names integers "integer" and booleans "tinyint(1)".
            if (in_array($column['type_name'], ['integer', 'tinyint'], true)
                && ! in_array($casts[$column['name']] ?? null, ['int', 'integer', 'bool', 'boolean', 'timestamp'], true)) {
                $uncast[] = $model->getTable().'.'.$column['name'];
            }
        }
    }

    expect($uncast)->toBe([]);
});

describe('on a database that returns numbers as strings', function () {
    beforeEach(function () {
        // The in-memory connection is shared by the whole run: afterEach puts it back.
        DB::connection()->getPdo()->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
        config()->set('queryproxy.migrations.enabled', true);
    });

    afterEach(function () {
        DB::connection()->getPdo()->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, false);
    });

    test('a rollback of the migration applied last can be requested and approved', function () {
        $world = MigrationRunWorld::make(2);
        $service = app(MigrationRunService::class);
        $approvals = app(MigrationRunApprovalService::class);

        expect(DB::table('project_migrations')->value('project_id'))->toBeString();

        $run = $service->requestApply($world->target->fresh(), $world->writer);
        $approvals->reject($run->fresh(), $world->dba, 'Not now');

        $applied = MigrationRun::factory()->create([
            'project_id' => $world->project->id,
            'connection_id' => $world->connection->id,
            'status' => MigrationRunStatus::Succeeded,
            'from_sequence' => 1,
            'to_sequence' => 2,
            'requested_by' => $world->dba->id,
        ]);

        foreach ([1, 2] as $sequence) {
            MigrationStep::factory()->applied()->create(['run_id' => $applied->id, 'migration_id' => $world->migrations[$sequence]->id, 'sequence' => $sequence]);
        }

        $rollback = $service->requestRollback($world->target->fresh(), $world->dba);
        $approvals->approve($rollback->fresh(), $world->otherDba);

        $step = MigrationStep::where('run_id', $rollback->id)->sole();

        expect($rollback->fresh()->kind)->toBe(MigrationRunKind::Rollback)
            ->and($step->sequence)->toBe(2)
            ->and($step->migration_id)->toBe($world->migrations[2]->id)
            ->and($step->status)->toBe(MigrationStepStatus::Pending);
    });

    test('the requester owns their request and their run, and reviews neither', function () {
        $world = MigrationRunWorld::make(1);
        $run = $world->pendingRun()->fresh();
        $request = QueryRequest::factory()->create([
            'team_id' => $world->project->team_id,
            'connection_id' => $world->connection->id,
            'user_id' => $world->dba->id,
        ])->fresh();
        $run->forceFill(['requested_by' => $world->dba->id])->save();
        $ownRun = $run->fresh();
        $dba = $world->dba->fresh();

        expect($request->user_id)->toBe($dba->id)
            ->and($ownRun->requested_by)->toBe($dba->id)
            // The DBA who filed them may not decide them (ADR-010).
            ->and(Gate::forUser($dba)->check('review', $request))->toBeFalse()
            ->and(Gate::forUser($dba)->check('review', $ownRun))->toBeFalse()
            ->and(Gate::forUser($dba)->check('cancel', $request))->toBeTrue()
            ->and(Gate::forUser($dba)->check('cancel', $ownRun))->toBeTrue()
            ->and(Gate::forUser($world->otherDba->fresh())->check('review', $request))->toBeTrue();
    });

    test('a developer made DBA still cannot decide their own access request', function () {
        $world = MigrationRunWorld::make(1);
        $requester = User::factory()->create();
        $world->project->team->users()->attach($requester, ['role' => 'developer']);
        $grants = app(GrantService::class);
        $pending = $grants->request($requester->fresh(), $world->connection->fresh(), GrantAccessLevel::Write, 60, 'Fix a row');

        $world->project->team->users()->updateExistingPivot($requester->id, ['role' => 'dba']);

        expect(fn () => $grants->approve($pending->fresh(), $requester->fresh()))
            ->toThrow(AuthorizationException::class, 'You cannot decide your own access request.');
    });
});
