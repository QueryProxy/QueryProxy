<?php

use App\Livewire\Migrations\ProjectIndex;
use App\Livewire\Migrations\ProjectShow;
use App\Models\Connection;
use App\Models\MigrationProject;
use App\Models\MigrationRun;
use App\Models\MigrationStep;
use App\Models\ProjectMigration;
use App\Models\Team;
use App\Models\User;
use App\Services\Migrations\MigrationEngineProbe;
use Livewire\Livewire;
use Tests\Support\MigrationUiWorld;

/**
 * The project pages of the migration feature (ADR-031). The rules behind them
 * are tested in the service tests; these drive them through the screens.
 */
// The connections of these tests point at no server.
beforeEach(fn () => $this->partialMock(MigrationEngineProbe::class, fn ($mock) => $mock->shouldReceive('version')->andReturn('PostgreSQL 17.6 on x86_64-pc-linux-gnu')));

test('the migration pages and the menu entry are gone while the feature is off', function () {
    $setup = MigrationUiWorld::make();
    config(['queryproxy.migrations.enabled' => false]);

    $this->actingAs($setup['dba'])->get('/migrations')->assertNotFound();
    $this->actingAs($setup['dba'])->get(route('migrations.projects.show', $setup['project']))->assertNotFound();
    $this->actingAs($setup['dba'])->get(route('migrations.create', $setup['project']))->assertNotFound();

    $this->actingAs($setup['dba'])->get('/dashboard')
        ->assertOk()
        ->assertDontSee(route('migrations.index'), escape: false);
});

test('a Livewire action stops answering when the feature is switched off after the page was opened', function () {
    $setup = MigrationUiWorld::make();

    $other = Connection::factory()->create(['team_id' => $setup['team']->id]);
    $component = Livewire::actingAs($setup['dba'])->test(ProjectShow::class, ['project' => $setup['project']])
        ->set('connectionId', (string) $other->id);

    config(['queryproxy.migrations.enabled' => false]);

    $component->call('addTarget')->assertNotFound();
    expect($setup['project']->targets()->count())->toBe(1);
});

test('the menu lists migrations for every role of the team once the feature is on', function (string $role) {
    $setup = MigrationUiWorld::make();

    $this->actingAs($setup[$role])->get('/dashboard')
        ->assertOk()
        ->assertSee(route('migrations.index'), escape: false);
})->with(['dba', 'developer', 'auditor']);

test('the project list shows the team\'s projects with their counts and no other team\'s', function () {
    $setup = MigrationUiWorld::make();
    ProjectMigration::factory()->published(1)->create(['project_id' => $setup['project']->id]);
    ProjectMigration::factory()->create(['project_id' => $setup['project']->id]);
    MigrationProject::factory()->create(['name' => 'foreign-project']);

    $this->actingAs($setup['developer'])->get('/migrations')
        ->assertOk()
        ->assertSee('orders-schema')
        ->assertDontSee('foreign-project')
        ->assertDontSee('New project');
});

test('the project list says so when the team has no project', function () {
    config(['queryproxy.migrations.enabled' => true]);
    $team = Team::factory()->create();
    $developer = User::factory()->create();
    $team->users()->attach($developer, ['role' => 'developer']);

    $this->actingAs($developer)->get('/migrations')
        ->assertOk()
        ->assertSee('No migration projects yet.')
        ->assertSee('Ask a DBA to create one.');
});

test('a dba creates a project and lands on its page; a developer cannot', function () {
    $setup = MigrationUiWorld::make();

    Livewire::actingAs($setup['dba'])->test(ProjectIndex::class)
        ->call('openForm')
        ->set('name', 'billing-schema')
        ->set('description', 'Invoices and payments')
        ->call('create')
        ->assertHasNoErrors();

    $created = MigrationProject::where('name', 'billing-schema')->first();

    expect($created)->not->toBeNull()
        ->and($created->team_id)->toBe($setup['team']->id);

    Livewire::actingAs($setup['developer'])->test(ProjectIndex::class)
        ->call('openForm')
        ->assertForbidden();

    Livewire::actingAs($setup['developer'])->test(ProjectIndex::class)
        ->set('name', 'sneaky')
        ->call('create')
        ->assertForbidden();

    expect(MigrationProject::where('name', 'sneaky')->exists())->toBeFalse();
});

test('creating a project shows the service\'s error for a taken name', function () {
    $setup = MigrationUiWorld::make();

    Livewire::actingAs($setup['dba'])->test(ProjectIndex::class)
        ->call('openForm')
        ->set('name', 'orders-schema')
        ->call('create')
        ->assertHasErrors(['name'])
        ->assertSee('already has a project with this name');
});

test('the project page shows migrations with their status, and each target with its ledger summary', function () {
    $setup = MigrationUiWorld::make();
    $project = $setup['project'];
    $target = $project->targets()->first();

    $first = ProjectMigration::factory()->published(1)->create(['project_id' => $project->id, 'title' => 'add nickname']);
    ProjectMigration::factory()->published(2)->create(['project_id' => $project->id, 'title' => 'add index']);
    ProjectMigration::factory()->create(['project_id' => $project->id, 'title' => 'half written']);
    ProjectMigration::factory()->withdrawn(3)->create(['project_id' => $project->id, 'title' => 'dropped idea']);

    // Migration 1 is applied on the target.
    $run = MigrationRun::factory()->create(['project_id' => $project->id, 'connection_id' => $target->connection_id]);
    MigrationStep::factory()->create(['run_id' => $run->id, 'migration_id' => $first->id, 'sequence' => 1]);

    $this->actingAs($setup['developer'])->get(route('migrations.projects.show', $project))
        ->assertOk()
        ->assertSeeInOrder(['half written', 'dropped idea', 'add index', 'add nickname'])
        ->assertSeeInOrder(['Draft', 'Withdrawn', 'Published'])
        ->assertSee('orders-prod')
        ->assertSee('PostgreSQL')
        ->assertSee('Applied')
        ->assertSee('Pending');
});

test('the project page of another team answers 404', function () {
    $setup = MigrationUiWorld::make();
    $foreign = MigrationProject::factory()->create();

    $this->actingAs($setup['dba'])->get(route('migrations.projects.show', $foreign))->assertNotFound();
});

test('a project without a target explains why nothing can be published', function () {
    $setup = MigrationUiWorld::make();
    $empty = MigrationProject::factory()->create(['team_id' => $setup['team']->id]);

    $this->actingAs($setup['dba'])->get(route('migrations.projects.show', $empty))
        ->assertOk()
        ->assertSee('No targets yet.')
        ->assertSee('No migrations yet.');
});

test('a dba adds and removes a target', function () {
    $setup = MigrationUiWorld::make();
    $other = Connection::factory()->create(['team_id' => $setup['team']->id, 'name' => 'orders-replica']);

    $component = Livewire::actingAs($setup['dba'])->test(ProjectShow::class, ['project' => $setup['project']])
        ->assertSee('Add a target')
        ->set('connectionId', (string) $other->id)
        ->call('addTarget')
        ->assertHasNoErrors()
        ->assertSee('orders-replica is now a target');

    expect($setup['project']->targets()->count())->toBe(2);

    $target = $setup['project']->targets()->where('connection_id', $other->id)->first();

    $component->call('removeTarget', $target->id)
        ->assertHasNoErrors()
        ->assertSee('orders-replica was removed');

    expect($setup['project']->targets()->count())->toBe(1);
});

test('adding a connection of another SQL dialect shows the service\'s error', function () {
    $setup = MigrationUiWorld::make();
    $mysql = Connection::factory()->create(['team_id' => $setup['team']->id, 'name' => 'orders-mysql', 'driver' => 'mysql']);

    Livewire::actingAs($setup['dba'])->test(ProjectShow::class, ['project' => $setup['project']])
        ->set('connectionId', (string) $mysql->id)
        ->call('addTarget')
        ->assertHasErrors(['connection'])
        ->assertSee('same SQL dialect');
});

test('a target with applied migrations cannot be removed and the reason is shown', function () {
    $setup = MigrationUiWorld::make();
    $project = $setup['project'];
    $target = $project->targets()->first();
    $migration = ProjectMigration::factory()->published(1)->create(['project_id' => $project->id]);
    $run = MigrationRun::factory()->create(['project_id' => $project->id, 'connection_id' => $target->connection_id]);
    MigrationStep::factory()->create(['run_id' => $run->id, 'migration_id' => $migration->id, 'sequence' => 1]);

    Livewire::actingAs($setup['dba'])->test(ProjectShow::class, ['project' => $project])
        ->call('removeTarget', $target->id)
        ->assertHasErrors(['target'])
        ->assertSee('cannot be removed');

    expect($project->targets()->count())->toBe(1);
});

test('a developer neither sees nor can use the target controls', function () {
    $setup = MigrationUiWorld::make();
    $other = Connection::factory()->create(['team_id' => $setup['team']->id]);
    $target = $setup['project']->targets()->first();

    $component = Livewire::actingAs($setup['developer'])->test(ProjectShow::class, ['project' => $setup['project']])
        ->assertDontSee('Add a target')
        ->assertDontSee('Baseline')
        ->assertSee('New migration');

    $component->set('connectionId', (string) $other->id)->call('addTarget')->assertForbidden();
    Livewire::actingAs($setup['developer'])->test(ProjectShow::class, ['project' => $setup['project']])
        ->call('removeTarget', $target->id)->assertForbidden();
    Livewire::actingAs($setup['developer'])->test(ProjectShow::class, ['project' => $setup['project']])
        ->call('openBaseline', $target->id)->assertForbidden();

    expect($setup['project']->targets()->count())->toBe(1);
});

test('an auditor reads the project page and finds no writing control', function () {
    $setup = MigrationUiWorld::make();
    ProjectMigration::factory()->published(1)->create(['project_id' => $setup['project']->id, 'title' => 'add nickname']);

    $this->actingAs($setup['auditor'])->get(route('migrations.projects.show', $setup['project']))
        ->assertOk()
        ->assertSee('add nickname')
        ->assertDontSee('New migration')
        ->assertDontSee('Add a target')
        ->assertDontSee('Baseline')
        ->assertDontSee('Remove');
});

test('a dba baselines a target that has nothing applied; the page then offers no second baseline', function () {
    $setup = MigrationUiWorld::make();
    $project = $setup['project'];
    $target = $project->targets()->first();
    ProjectMigration::factory()->published(1)->create(['project_id' => $project->id, 'title' => 'first']);
    ProjectMigration::factory()->published(2)->create(['project_id' => $project->id, 'title' => 'second']);

    Livewire::actingAs($setup['dba'])->test(ProjectShow::class, ['project' => $project])
        ->assertSee('Baseline')
        ->call('openBaseline', $target->id)
        ->assertSee('Applied through')
        ->call('baseline')
        ->assertHasErrors(['sequence'])
        ->set('baselineThrough', '2')
        ->set('baselineNote', 'restored from the old system')
        ->call('baseline')
        ->assertHasNoErrors()
        ->assertSee('up to #2 are marked as applied')
        ->assertDontSee('Applied through')
        ->assertDontSee('>Baseline<', escape: false);

    expect(MigrationStep::count())->toBe(2);
});

test('a locked target is flagged on the project page and in the list', function () {
    $setup = MigrationUiWorld::make();
    $setup['project']->targets()->first()->forceFill(['state' => 'locked', 'locked_reason' => 'failed'])->save();

    $this->actingAs($setup['developer'])->get(route('migrations.projects.show', $setup['project']))
        ->assertOk()
        ->assertSee('Locked: Failed');

    $this->actingAs($setup['developer'])->get('/migrations')
        ->assertOk()
        ->assertSee('1 locked');
});

test('an open project page stops rendering once the user is no longer a member of the project\'s team', function () {
    $setup = MigrationUiWorld::make();
    $other = Team::factory()->create();
    $other->users()->attach($setup['developer'], ['role' => 'developer']);

    $component = Livewire::actingAs($setup['developer'])->test(ProjectShow::class, ['project' => $setup['project']]);

    $setup['team']->users()->detach($setup['developer']);
    // A real request loads the user afresh; the test reuses one instance.
    $setup['developer']->unsetRelation('teams');
    session(['current_team_id' => $other->id]);

    $component->call('$refresh')->assertForbidden();
});
