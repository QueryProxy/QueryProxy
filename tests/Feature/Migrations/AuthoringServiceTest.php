<?php

use App\Enums\MigrationRunKind;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationTxMode;
use App\Enums\ProjectMigrationStatus;
use App\Models\AuditLog;
use App\Models\Connection;
use App\Models\MigrationProject;
use App\Models\MigrationRun;
use App\Models\MigrationStep;
use App\Models\MigrationTarget;
use App\Models\ProjectMigration;
use App\Models\Team;
use App\Models\User;
use App\Services\Migrations\MigrationAuthoringService;
use App\Services\Migrations\MigrationChecksum;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * A project with a target of the given driver and one user per role.
 *
 * @return array{project: MigrationProject, dba: User, developer: User, auditor: User}
 */
function authoringProject(string $driver = 'pgsql'): array
{
    $team = Team::factory()->create();
    $users = [];

    foreach (['dba', 'developer', 'auditor'] as $role) {
        $users[$role] = User::factory()->create();
        $team->users()->attach($users[$role], ['role' => $role]);
    }

    $project = MigrationProject::factory()->create(['team_id' => $team->id]);
    MigrationTarget::factory()->create([
        'project_id' => $project->id,
        'connection_id' => Connection::factory()->create(['team_id' => $team->id, 'driver' => $driver])->id,
    ]);

    return ['project' => $project, ...$users];
}

function draftIn(MigrationProject $project, User $author, string $up = 'ALTER TABLE users ADD COLUMN nickname VARCHAR(50)', ?string $down = null): ProjectMigration
{
    return app(MigrationAuthoringService::class)->createDraft($project, $author, 'Add nickname', $up, $down);
}

test('a developer and a dba write drafts; an auditor and a stranger cannot', function () {
    ['project' => $project, 'dba' => $dba, 'developer' => $developer, 'auditor' => $auditor] = authoringProject();
    $service = app(MigrationAuthoringService::class);

    $byDeveloper = $service->createDraft($project, $developer, ' Add nickname ', 'ALTER TABLE users ADD COLUMN nickname text', "  \n", 30);
    $byDba = $service->createDraft($project, $dba, 'Drop nickname', 'ALTER TABLE users DROP COLUMN nickname', 'ALTER TABLE users ADD COLUMN nickname text');

    expect($byDeveloper->status)->toBe(ProjectMigrationStatus::Draft)
        ->and($byDeveloper->title)->toBe('Add nickname')
        ->and($byDeveloper->down_sql)->toBeNull()
        ->and($byDeveloper->timeout_seconds)->toBe(30)
        ->and($byDeveloper->sequence)->toBeNull()
        ->and($byDba->down_sql)->not->toBeNull()
        ->and(AuditLog::where('action', 'migration.draft_created')->count())->toBe(2);

    foreach ([$auditor, User::factory()->create()] as $user) {
        expect(fn () => $service->createDraft($project, $user, 'Nope', 'SELECT 1'))->toThrow(AuthorizationException::class);
    }

    expect(ProjectMigration::count())->toBe(2);
});

test('the audit record of a draft does not carry its scripts', function () {
    ['project' => $project, 'developer' => $developer] = authoringProject();

    draftIn($project, $developer, "UPDATE users SET email = 'secret@example.com' WHERE id = 1");

    $log = AuditLog::where('action', 'migration.draft_created')->sole();

    expect(json_encode($log->metadata))->not->toContain('secret@example.com')
        ->and($log->sql)->toBeNull();
});

test('a draft needs a title and an up script, and its timeout stays under the ceiling', function () {
    ['project' => $project, 'developer' => $developer] = authoringProject();
    $service = app(MigrationAuthoringService::class);
    $ceiling = (int) config('queryproxy.migrations.timeout');

    expect(fn () => $service->createDraft($project, $developer, '', 'SELECT 1'))->toThrow(ValidationException::class)
        ->and(fn () => $service->createDraft($project, $developer, 'Empty', "  \n"))->toThrow(ValidationException::class)
        ->and(fn () => $service->createDraft($project, $developer, 'Slow', 'SELECT 1', null, $ceiling + 1))->toThrow(ValidationException::class)
        ->and(fn () => $service->createDraft($project, $developer, 'Zero', 'SELECT 1', null, 0))->toThrow(ValidationException::class)
        ->and(ProjectMigration::count())->toBe(0);
});

test('a draft can be edited by any writer of the team', function () {
    ['project' => $project, 'dba' => $dba, 'developer' => $developer, 'auditor' => $auditor] = authoringProject();
    $service = app(MigrationAuthoringService::class);
    $draft = draftIn($project, $developer);

    expect(fn () => $service->updateDraft($draft, $auditor, 'Hacked', 'DROP TABLE users'))->toThrow(AuthorizationException::class);

    $updated = $service->updateDraft($draft, $dba, 'Add nickname v2', 'ALTER TABLE users ADD COLUMN nickname text', 'ALTER TABLE users DROP COLUMN nickname');

    expect($updated->title)->toBe('Add nickname v2')
        ->and($updated->up_sql)->toBe('ALTER TABLE users ADD COLUMN nickname text')
        ->and($updated->down_sql)->toBe('ALTER TABLE users DROP COLUMN nickname')
        ->and($updated->created_by)->toBe($developer->id)
        ->and(AuditLog::where('action', 'migration.draft_updated')->count())->toBe(1);
});

test('publishing numbers the migration, decides its transaction mode and freezes it with a checksum', function () {
    ['project' => $project, 'developer' => $developer] = authoringProject();
    $draft = draftIn($project, $developer, 'ALTER TABLE users ADD COLUMN nickname text', 'ALTER TABLE users DROP COLUMN nickname');

    $published = app(MigrationAuthoringService::class)->publish($draft, $developer);

    expect($published->status)->toBe(ProjectMigrationStatus::Published)
        ->and($published->sequence)->toBe(1)
        ->and($published->tx_mode)->toBe(MigrationTxMode::Transactional)
        ->and($published->checksum)->toBe(MigrationChecksum::for('ALTER TABLE users ADD COLUMN nickname text', 'ALTER TABLE users DROP COLUMN nickname'))
        ->and(MigrationChecksum::matches($published))->toBeTrue()
        ->and($published->published_by)->toBe($developer->id)
        ->and($published->published_at)->not->toBeNull()
        ->and($project->refresh()->last_sequence)->toBe(1);

    $log = AuditLog::where('action', 'migration.published')->sole();

    expect($log->metadata['sequence'])->toBe(1)
        ->and($log->metadata['checksum'])->toBe($published->checksum);
});

test('a published migration cannot be changed', function () {
    ['project' => $project, 'dba' => $dba] = authoringProject();
    $service = app(MigrationAuthoringService::class);
    $migration = $service->publish(draftIn($project, $dba), $dba);

    expect(fn () => $service->updateDraft($migration, $dba, 'Changed', 'DROP TABLE users'))->toThrow(ValidationException::class);

    $fresh = $migration->fresh();

    expect($fresh->title)->toBe('Add nickname')
        ->and($fresh->up_sql)->toBe('ALTER TABLE users ADD COLUMN nickname VARCHAR(50)')
        ->and(MigrationChecksum::matches($fresh))->toBeTrue();
});

test('a migration whose stored content was tampered with no longer matches its checksum', function () {
    ['project' => $project, 'dba' => $dba] = authoringProject();
    $migration = app(MigrationAuthoringService::class)->publish(draftIn($project, $dba), $dba);

    // Directly in the database, behind the service's back.
    ProjectMigration::whereKey($migration->id)->update(['up_sql' => 'DROP TABLE users']);

    expect(MigrationChecksum::matches($migration->fresh()))->toBeFalse();
});

test('the checksum depends on both scripts and does not let one borrow bytes from the other', function () {
    expect(MigrationChecksum::for('a', 'bc'))->not->toBe(MigrationChecksum::for('ab', 'c'))
        ->and(MigrationChecksum::for('a', null))->toBe(MigrationChecksum::for('a', ''))
        ->and(MigrationChecksum::for('a', 'b'))->not->toBe(MigrationChecksum::for('a', null));
});

test('two publishes in one project get consecutive numbers', function () {
    ['project' => $project, 'dba' => $dba, 'developer' => $developer] = authoringProject();
    $service = app(MigrationAuthoringService::class);

    $first = draftIn($project, $dba);
    $second = draftIn($project, $developer, 'ALTER TABLE users ADD COLUMN bio text');

    // Published in the opposite order to the one they were written in.
    $secondPublished = $service->publish($second, $developer);
    $firstPublished = $service->publish($first, $dba);

    expect($secondPublished->sequence)->toBe(1)
        ->and($firstPublished->sequence)->toBe(2)
        ->and($project->refresh()->last_sequence)->toBe(2);
});

test('the same draft cannot be published twice, even from a stale copy', function () {
    ['project' => $project, 'dba' => $dba] = authoringProject();
    $service = app(MigrationAuthoringService::class);
    $draft = draftIn($project, $dba);
    $staleCopy = ProjectMigration::find($draft->id);

    $service->publish($draft, $dba);

    expect(fn () => $service->publish($staleCopy, $dba))->toThrow(ValidationException::class)
        ->and($project->refresh()->last_sequence)->toBe(1)
        ->and(ProjectMigration::find($draft->id)->sequence)->toBe(1)
        ->and(AuditLog::where('action', 'migration.published')->count())->toBe(1);
});

test('a withdrawn number is not handed out again', function () {
    ['project' => $project, 'dba' => $dba] = authoringProject();
    $service = app(MigrationAuthoringService::class);

    $service->publish(draftIn($project, $dba), $dba);
    $second = $service->publish(draftIn($project, $dba, 'ALTER TABLE users ADD COLUMN bio text'), $dba);

    $service->withdraw($second, $dba);

    $third = $service->publish(draftIn($project, $dba, 'ALTER TABLE users ADD COLUMN age int'), $dba);

    expect($third->sequence)->toBe(3)
        ->and($project->refresh()->last_sequence)->toBe(3)
        ->and(ProjectMigration::where('project_id', $project->id)->where('sequence', 2)->count())->toBe(1);
});

test('an auditor cannot publish or withdraw', function () {
    ['project' => $project, 'dba' => $dba, 'auditor' => $auditor] = authoringProject();
    $service = app(MigrationAuthoringService::class);
    $draft = draftIn($project, $dba);

    expect(fn () => $service->publish($draft, $auditor))->toThrow(AuthorizationException::class);

    $published = $service->publish($draft, $dba);

    expect(fn () => $service->withdraw($published, $auditor))->toThrow(AuthorizationException::class)
        ->and($published->fresh()->status)->toBe(ProjectMigrationStatus::Published);
});

test('the guard refuses a script at publish and the draft stays a draft with no number spent', function () {
    ['project' => $project, 'dba' => $dba] = authoringProject();
    $service = app(MigrationAuthoringService::class);

    $withTransactionControl = draftIn($project, $dba, "BEGIN;\nALTER TABLE users ADD COLUMN nickname text;\nCOMMIT;");
    $withBadDown = draftIn($project, $dba, 'ALTER TABLE users ADD COLUMN nickname text', 'DELETE FROM users');

    foreach ([$withTransactionControl, $withBadDown] as $draft) {
        expect(fn () => $service->publish($draft, $dba))->toThrow(ValidationException::class);

        $fresh = $draft->fresh();

        expect($fresh->status)->toBe(ProjectMigrationStatus::Draft)
            ->and($fresh->sequence)->toBeNull()
            ->and($fresh->checksum)->toBeNull();
    }

    expect($project->refresh()->last_sequence)->toBe(0)
        ->and(AuditLog::where('action', 'migration.published')->count())->toBe(0);
});

test('the violation of a script is reported under the script it belongs to', function () {
    ['project' => $project, 'dba' => $dba] = authoringProject();

    try {
        app(MigrationAuthoringService::class)->publish(draftIn($project, $dba, 'ALTER TABLE users ADD COLUMN x int', 'DELETE FROM users'), $dba);
        $this->fail('The publish should have been refused.');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey('down_sql')->not->toHaveKey('up_sql')
            ->and($e->errors()['down_sql'][0])->toStartWith('Down script: ');
    }
});

test('on PostgreSQL a statement that cannot run in a transaction must be alone; it publishes as non transactional', function () {
    ['project' => $project, 'dba' => $dba] = authoringProject('pgsql');
    $service = app(MigrationAuthoringService::class);

    $mixed = draftIn($project, $dba, "CREATE INDEX CONCURRENTLY idx_users_email ON users (email);\nALTER TABLE users ADD COLUMN x int;");

    expect(fn () => $service->publish($mixed, $dba))->toThrow(ValidationException::class);

    $alone = $service->publish(draftIn($project, $dba, 'CREATE INDEX CONCURRENTLY idx_users_email ON users (email)'), $dba);

    expect($alone->tx_mode)->toBe(MigrationTxMode::NonTransactional)
        ->and($alone->sequence)->toBe(1);
});

test('on MySQL a migration publishes statement by statement', function () {
    ['project' => $project, 'dba' => $dba] = authoringProject('mysql');

    $published = app(MigrationAuthoringService::class)->publish(
        draftIn($project, $dba, "ALTER TABLE users ADD COLUMN a int;\nALTER TABLE users ADD COLUMN b int;"),
        $dba,
    );

    expect($published->tx_mode)->toBe(MigrationTxMode::PerStatement);
});

test('a project without a target cannot publish: there is no database to judge the script against', function () {
    $team = Team::factory()->create();
    $dba = User::factory()->create();
    $team->users()->attach($dba, ['role' => 'dba']);
    $project = MigrationProject::factory()->create(['team_id' => $team->id]);
    $draft = draftIn($project, $dba);

    expect(fn () => app(MigrationAuthoringService::class)->publish($draft, $dba))->toThrow(ValidationException::class)
        ->and($draft->fresh()->status)->toBe(ProjectMigrationStatus::Draft);
});

test('review reports what publishing would say without saving anything', function () {
    ['project' => $project, 'dba' => $dba] = authoringProject();
    $service = app(MigrationAuthoringService::class);

    $ok = $service->review($project, 'ALTER TABLE users ADD COLUMN x int');
    $refused = $service->review($project, "COMMIT;\nALTER TABLE users ADD COLUMN x int");

    expect($ok['violations'])->toBe([])
        ->and($ok['tx_mode'])->toBe(MigrationTxMode::Transactional)
        ->and($refused['violations'])->toHaveKey('up_sql')
        ->and($refused['tx_mode'])->toBeNull()
        ->and(ProjectMigration::count())->toBe(0);
});

test('a migration that no target has can be withdrawn', function () {
    ['project' => $project, 'dba' => $dba] = authoringProject();
    $service = app(MigrationAuthoringService::class);
    $migration = $service->publish(draftIn($project, $dba), $dba);

    $withdrawn = $service->withdraw($migration, $dba);

    expect($withdrawn->status)->toBe(ProjectMigrationStatus::Withdrawn)
        ->and($withdrawn->withdrawn_at)->not->toBeNull()
        ->and(AuditLog::where('action', 'migration.withdrawn')->count())->toBe(1);
});

test('a draft or an already withdrawn migration cannot be withdrawn', function () {
    ['project' => $project, 'dba' => $dba] = authoringProject();
    $service = app(MigrationAuthoringService::class);
    $draft = draftIn($project, $dba);

    expect(fn () => $service->withdraw($draft, $dba))->toThrow(ValidationException::class);

    $migration = $service->publish($draft, $dba);
    $service->withdraw($migration, $dba);

    expect(fn () => $service->withdraw($migration, $dba))->toThrow(ValidationException::class);
});

/** A step of the migration in a run of the project's first target. */
function stepOnTarget(ProjectMigration $migration, MigrationStepStatus $status, array $attributes = [], MigrationRunStatus $runStatus = MigrationRunStatus::Succeeded): MigrationStep
{
    $target = MigrationTarget::where('project_id', $migration->project_id)->firstOrFail();
    $run = MigrationRun::factory()->create([
        'project_id' => $target->project_id,
        'connection_id' => $target->connection_id,
        'kind' => MigrationRunKind::Apply,
        'status' => $runStatus,
        'from_sequence' => $migration->sequence,
        'to_sequence' => $migration->sequence,
    ]);

    return MigrationStep::factory()->create([
        'run_id' => $run->id,
        'migration_id' => $migration->id,
        'sequence' => $migration->sequence,
        'status' => $status,
        ...$attributes,
    ]);
}

test('a migration applied on a target cannot be withdrawn', function (MigrationStepStatus $status) {
    ['project' => $project, 'dba' => $dba] = authoringProject();
    $service = app(MigrationAuthoringService::class);
    $migration = $service->publish(draftIn($project, $dba), $dba);
    stepOnTarget($migration, $status);

    expect(fn () => $service->withdraw($migration, $dba))->toThrow(ValidationException::class)
        ->and($migration->fresh()->status)->toBe(ProjectMigrationStatus::Published)
        ->and(AuditLog::where('action', 'migration.withdrawn')->count())->toBe(0);
})->with([
    MigrationStepStatus::Applied,
    MigrationStepStatus::ResolvedApplied,
    MigrationStepStatus::Partial,
    MigrationStepStatus::Unknown,
    MigrationStepStatus::Running,
]);

test('a migration in an open run cannot be withdrawn, with or without a step yet', function () {
    ['project' => $project, 'dba' => $dba] = authoringProject();
    $service = app(MigrationAuthoringService::class);
    $migration = $service->publish(draftIn($project, $dba), $dba);
    $target = MigrationTarget::where('project_id', $project->id)->firstOrFail();

    $run = MigrationRun::factory()->status(MigrationRunStatus::Pending)->create([
        'project_id' => $project->id,
        'connection_id' => $target->connection_id,
        'from_sequence' => 1,
        'to_sequence' => 1,
    ]);

    expect(fn () => $service->withdraw($migration, $dba))->toThrow(ValidationException::class);

    // Once the run is over without touching the migration it can go.
    $run->forceFill(['status' => MigrationRunStatus::Rejected])->save();

    expect($service->withdraw($migration, $dba)->status)->toBe(ProjectMigrationStatus::Withdrawn);
});

test('a migration that was applied and then rolled back can be withdrawn', function () {
    ['project' => $project, 'dba' => $dba] = authoringProject();
    $service = app(MigrationAuthoringService::class);
    $migration = $service->publish(draftIn($project, $dba), $dba);
    stepOnTarget($migration, MigrationStepStatus::Applied, ['rolled_back_at' => now()]);

    expect($service->withdraw($migration, $dba)->status)->toBe(ProjectMigrationStatus::Withdrawn);
});

// A dba may, when it was not applied: WithdrawLockedTest.
test('a migration a locked target waits on cannot be withdrawn by a developer', function () {
    ['project' => $project, 'dba' => $dba, 'developer' => $developer] = authoringProject();
    $service = app(MigrationAuthoringService::class);
    $migration = $service->publish(draftIn($project, $dba), $dba);
    $step = stepOnTarget($migration, MigrationStepStatus::NotApplied, [], MigrationRunStatus::Failed);

    MigrationTarget::where('project_id', $project->id)->update(['state' => 'locked', 'locked_reason' => 'failed', 'locked_step_id' => $step->id]);

    expect(fn () => $service->withdraw($migration, $developer))->toThrow(ValidationException::class, 'resolve the lock first');
});

/**
 * A migration applied and then taken back: the apply step carries rolled_back_at,
 * the rollback run has a step of its own for the `down` script.
 */
function rolledBackMigration(ProjectMigration $migration, MigrationStepStatus $rollbackStatus): void
{
    stepOnTarget($migration, MigrationStepStatus::Applied, ['rolled_back_at' => now()]);

    $target = MigrationTarget::where('project_id', $migration->project_id)->firstOrFail();
    $run = MigrationRun::factory()->create([
        'project_id' => $target->project_id,
        'connection_id' => $target->connection_id,
        'kind' => MigrationRunKind::Rollback,
        'status' => MigrationRunStatus::Succeeded,
        'from_sequence' => $migration->sequence,
        'to_sequence' => $migration->sequence,
    ]);

    MigrationStep::factory()->create([
        'run_id' => $run->id,
        'migration_id' => $migration->id,
        'sequence' => $migration->sequence,
        'status' => $rollbackStatus,
    ]);
}

test('a migration taken back by a rollback run can be withdrawn, although the rollback step is applied', function () {
    ['project' => $project, 'dba' => $dba] = authoringProject();
    $service = app(MigrationAuthoringService::class);
    $migration = $service->publish(draftIn($project, $dba), $dba);
    rolledBackMigration($migration, MigrationStepStatus::Applied);

    expect($service->withdraw($migration, $dba)->status)->toBe(ProjectMigrationStatus::Withdrawn);
});

test('a rollback that is unfinished or in doubt keeps the migration from being withdrawn', function (MigrationStepStatus $status) {
    ['project' => $project, 'dba' => $dba] = authoringProject();
    $service = app(MigrationAuthoringService::class);
    $migration = $service->publish(draftIn($project, $dba), $dba);
    rolledBackMigration($migration, $status);

    expect(fn () => $service->withdraw($migration, $dba))->toThrow(ValidationException::class)
        ->and($migration->fresh()->status)->toBe(ProjectMigrationStatus::Published);
})->with([MigrationStepStatus::Partial, MigrationStepStatus::Unknown, MigrationStepStatus::Running]);

test('the open run check uses the stored number, not the one on a copy loaded before the publish', function () {
    ['project' => $project, 'dba' => $dba] = authoringProject();
    $service = app(MigrationAuthoringService::class);
    $draft = draftIn($project, $dba);
    $staleCopy = ProjectMigration::find($draft->id);

    $service->publish($draft, $dba);

    $target = MigrationTarget::where('project_id', $project->id)->firstOrFail();
    MigrationRun::factory()->status(MigrationRunStatus::Pending)->create([
        'project_id' => $project->id,
        'connection_id' => $target->connection_id,
        'from_sequence' => 1,
        'to_sequence' => 1,
    ]);

    expect($staleCopy->sequence)->toBeNull()
        ->and(fn () => $service->withdraw($staleCopy, $dba))->toThrow(ValidationException::class)
        ->and($draft->fresh()->status)->toBe(ProjectMigrationStatus::Published);
});
