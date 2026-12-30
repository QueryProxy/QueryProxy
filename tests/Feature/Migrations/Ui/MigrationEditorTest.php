<?php

use App\Enums\MigrationTxMode;
use App\Enums\ProjectMigrationStatus;
use App\Livewire\Migrations\MigrationEditor;
use App\Livewire\Migrations\MigrationShow;
use App\Models\MigrationProject;
use App\Models\ProjectMigration;
use App\Models\Team;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\MigrationUiWorld;

/**
 * The migration editor and the read-only migration page (ADR-031). The guard
 * and the publish rules are tested in AuthoringServiceTest; these drive them
 * through the screens. MigrationUiWorld::make() lives in ProjectPagesTest.
 */
function editorOn(array $setup, string $role, ?ProjectMigration $draft = null): Testable
{
    $params = ['project' => $setup['project']] + ($draft ? ['migration' => $draft->id] : []);

    return Livewire::actingAs($setup[$role])->test(MigrationEditor::class, $params);
}

test('a developer writes a draft, checks it, and publishes it', function () {
    $setup = MigrationUiWorld::make();

    $component = editorOn($setup, 'developer')
        ->set('title', 'Add nickname to users')
        ->set('upSql', 'ALTER TABLE users ADD COLUMN nickname VARCHAR(50)')
        ->set('downSql', 'ALTER TABLE users DROP COLUMN nickname')
        ->call('check')
        ->assertHasNoErrors()
        ->assertSee('Guards passed')
        ->assertSee('Transactional');

    expect(ProjectMigration::count())->toBe(0);

    $component->call('saveDraft')->assertHasNoErrors()->assertSee('Draft saved.');

    $draft = ProjectMigration::first();

    expect($draft->status)->toBe(ProjectMigrationStatus::Draft)
        ->and($draft->title)->toBe('Add nickname to users')
        ->and($draft->down_sql)->toBe('ALTER TABLE users DROP COLUMN nickname');

    $component->set('title', 'Add nickname')->call('publish')->assertHasNoErrors()->assertRedirect(
        route('migrations.show', ['project' => $setup['project']->id, 'migration' => $draft->id]),
    );

    $published = $draft->refresh();

    expect(ProjectMigration::count())->toBe(1)
        ->and($published->status)->toBe(ProjectMigrationStatus::Published)
        ->and($published->title)->toBe('Add nickname')
        ->and($published->sequence)->toBe(1)
        ->and($published->tx_mode)->toBe(MigrationTxMode::Transactional)
        ->and($published->published_by)->toBe($setup['developer']->id);
});

test('publishing a new migration in one go creates and publishes it', function () {
    $setup = MigrationUiWorld::make();

    editorOn($setup, 'developer')
        ->set('title', 'Add index')
        ->set('upSql', 'CREATE INDEX idx_users_email ON users (email)')
        ->call('publish')
        ->assertHasNoErrors()
        ->assertRedirect();

    expect(ProjectMigration::first()->sequence)->toBe(1);
});

test('an open draft is loaded into the editor, and saving changes the same row', function () {
    $setup = MigrationUiWorld::make();
    $draft = ProjectMigration::factory()->create([
        'project_id' => $setup['project']->id,
        'title' => 'half written',
        'up_sql' => 'ALTER TABLE users ADD COLUMN a int',
        'timeout_seconds' => 120,
    ]);

    editorOn($setup, 'dba', $draft)
        ->assertSet('title', 'half written')
        ->assertSet('upSql', 'ALTER TABLE users ADD COLUMN a int')
        ->assertSet('timeoutSeconds', '120')
        ->assertSee('Edit draft')
        ->set('upSql', 'ALTER TABLE users ADD COLUMN b int')
        ->set('timeoutSeconds', '300')
        ->call('saveDraft')
        ->assertHasNoErrors();

    $draft->refresh();

    expect(ProjectMigration::count())->toBe(1)
        ->and($draft->up_sql)->toBe('ALTER TABLE users ADD COLUMN b int')
        ->and($draft->timeout_seconds)->toBe(300);
});

test('a refused publish shows the guard message with the statement and leaves the draft saved', function () {
    $setup = MigrationUiWorld::make();

    editorOn($setup, 'developer')
        ->set('title', 'Clean up users')
        ->set('upSql', "ALTER TABLE users ADD COLUMN flag int;\nDELETE FROM users;")
        ->call('publish')
        ->assertNoRedirect()
        ->assertSee('Blocked by guards')
        ->assertSee('Up script.')
        ->assertSee('Statement 2: DELETE without a WHERE clause is not allowed.')
        ->assertSee('DELETE FROM users')
        ->assertSee('the guard refused the scripts');

    $draft = ProjectMigration::first();

    expect($draft->status)->toBe(ProjectMigrationStatus::Draft)
        ->and($draft->sequence)->toBeNull();
});

test('a guard message about the down script names the down script', function () {
    $setup = MigrationUiWorld::make();

    editorOn($setup, 'developer')
        ->set('upSql', 'ALTER TABLE users ADD COLUMN flag int')
        ->set('downSql', 'DROP DATABASE orders')
        ->call('check')
        ->assertSee('Down script.')
        ->assertSee('DROP DATABASE is not allowed')
        ->assertSee('DROP DATABASE orders');
});

test('a change to a script clears what the guard said about the old text', function () {
    $setup = MigrationUiWorld::make();

    editorOn($setup, 'developer')
        ->set('upSql', 'DELETE FROM users')
        ->call('check')
        ->assertSee('Blocked by guards')
        ->set('upSql', 'DELETE FROM users WHERE id = 1')
        ->assertDontSee('Blocked by guards');
});

test('publishing needs a target and the editor says so', function () {
    $setup = MigrationUiWorld::make();
    $empty = MigrationProject::factory()->create(['team_id' => $setup['team']->id]);

    Livewire::actingAs($setup['developer'])->test(MigrationEditor::class, ['project' => $empty])
        ->assertSee('This project has no target yet.')
        ->set('title', 'x')
        ->set('upSql', 'ALTER TABLE users ADD COLUMN a int')
        ->call('publish')
        ->assertNoRedirect()
        ->assertSee('Add a target to the project before publishing');

    expect(ProjectMigration::first()->status)->toBe(ProjectMigrationStatus::Draft);
});

test('a MySQL project gets the statement-by-statement warning and the per statement mode', function () {
    $setup = MigrationUiWorld::make('mysql');

    editorOn($setup, 'developer')
        ->assertSee('MySQL and MariaDB commit DDL as they go')
        ->set('upSql', 'ALTER TABLE users ADD COLUMN a int')
        ->call('check')
        ->assertSee('Guards passed')
        ->assertSee('Per statement');
});

test('a PostgreSQL project does not get the MySQL warning', function () {
    $setup = MigrationUiWorld::make();

    editorOn($setup, 'developer')->assertDontSee('commit DDL as they go');
});

test('the editor refuses an empty title, an empty up script and a bad timeout', function () {
    $setup = MigrationUiWorld::make();

    editorOn($setup, 'developer')
        ->call('saveDraft')
        ->assertHasErrors(['title', 'up_sql']);

    editorOn($setup, 'developer')
        ->set('title', 'x')
        ->set('upSql', 'ALTER TABLE users ADD COLUMN a int')
        ->set('timeoutSeconds', 'soon')
        ->call('saveDraft')
        ->assertHasErrors(['timeout_seconds']);

    editorOn($setup, 'developer')
        ->set('title', 'x')
        ->set('upSql', 'ALTER TABLE users ADD COLUMN a int')
        ->set('timeoutSeconds', '999999')
        ->call('saveDraft')
        ->assertHasErrors(['timeout_seconds']);

    expect(ProjectMigration::count())->toBe(0);
});

test('a published migration has no editing field and its edit address leads to the read-only page', function () {
    $setup = MigrationUiWorld::make();
    $published = ProjectMigration::factory()->published(1)->create(['project_id' => $setup['project']->id, 'title' => 'frozen one']);

    $this->actingAs($setup['developer'])->get(route('migrations.show', ['project' => $setup['project']->id, 'migration' => $published->id]))
        ->assertOk()
        ->assertSee('frozen one')
        ->assertSee('ALTER TABLE users ADD COLUMN nickname VARCHAR(50)')
        ->assertDontSee('Edit draft')
        ->assertDontSee('<textarea', escape: false)
        ->assertDontSee('wire:model', escape: false)
        ->assertDontSee('migrationEditor', escape: false);

    $this->actingAs($setup['developer'])->get(route('migrations.edit', ['project' => $setup['project']->id, 'migration' => $published->id]))
        ->assertRedirect(route('migrations.show', ['project' => $setup['project']->id, 'migration' => $published->id]));
});

test('a migration published in another tab cannot be saved over', function () {
    $setup = MigrationUiWorld::make();
    $draft = ProjectMigration::factory()->create(['project_id' => $setup['project']->id, 'up_sql' => 'ALTER TABLE users ADD COLUMN a int']);

    $component = editorOn($setup, 'developer', $draft);

    ProjectMigration::query()->whereKey($draft->id)->update(['status' => 'published', 'sequence' => 1]);

    $component->set('upSql', 'ALTER TABLE users ADD COLUMN b int')
        ->call('saveDraft')
        ->assertHasErrors(['migration'])
        ->assertSee('no longer a draft');

    expect($draft->refresh()->up_sql)->toBe('ALTER TABLE users ADD COLUMN a int');
});

test('a draft page shows the edit link to a writer and not to an auditor', function () {
    $setup = MigrationUiWorld::make();
    $draft = ProjectMigration::factory()->create(['project_id' => $setup['project']->id]);
    $url = route('migrations.show', ['project' => $setup['project']->id, 'migration' => $draft->id]);

    $this->actingAs($setup['developer'])->get($url)->assertOk()->assertSee('Edit draft');
    $this->actingAs($setup['auditor'])->get($url)->assertOk()->assertDontSee('Edit draft');
});

test('an auditor sees the migration with its literals redacted and the raw text never reaches the page', function () {
    $setup = MigrationUiWorld::make();
    $migration = ProjectMigration::factory()->published(1)->create([
        'project_id' => $setup['project']->id,
        'up_sql' => "UPDATE users SET email = 'secret@example.com' WHERE id = 4711",
        'down_sql' => "UPDATE users SET email = 'old@example.com' WHERE id = 4711",
    ]);
    $url = route('migrations.show', ['project' => $setup['project']->id, 'migration' => $migration->id]);

    $this->actingAs($setup['auditor'])->get($url)
        ->assertOk()
        ->assertSee('Up script (literals redacted)', escape: false)
        ->assertSee('UPDATE users SET email = ? WHERE id = ?')
        ->assertDontSee('secret@example.com')
        ->assertDontSee('old@example.com')
        ->assertDontSee('4711')
        ->assertDontSee('Withdraw')
        ->assertDontSee('Edit draft');

    $this->actingAs($setup['developer'])->get($url)
        ->assertOk()
        ->assertSee('secret@example.com')
        ->assertSee('Withdraw');
});

test('an auditor sees no SQL at all when it cannot be redacted safely', function () {
    $setup = MigrationUiWorld::make();
    $migration = ProjectMigration::factory()->published(1)->create([
        'project_id' => $setup['project']->id,
        'up_sql' => "UPDATE users SET email = 'never closed WHERE id = 1",
    ]);

    $this->actingAs($setup['auditor'])->get(route('migrations.show', ['project' => $setup['project']->id, 'migration' => $migration->id]))
        ->assertOk()
        ->assertSee('SQL hidden')
        ->assertDontSee('never closed');
});

test('an auditor cannot open the editor, write, publish or withdraw', function () {
    $setup = MigrationUiWorld::make();
    $draft = ProjectMigration::factory()->create(['project_id' => $setup['project']->id]);
    $published = ProjectMigration::factory()->published(1)->create(['project_id' => $setup['project']->id]);

    $this->actingAs($setup['auditor'])->get(route('migrations.create', $setup['project']))->assertForbidden();
    $this->actingAs($setup['auditor'])->get(route('migrations.edit', ['project' => $setup['project']->id, 'migration' => $draft->id]))->assertForbidden();

    Livewire::actingAs($setup['auditor'])->test(MigrationShow::class, ['project' => $setup['project'], 'migration' => $published])
        ->call('withdraw')
        ->assertForbidden();

    expect($published->refresh()->status)->toBe(ProjectMigrationStatus::Published);
});

test('a developer withdraws a published migration that no target has', function () {
    $setup = MigrationUiWorld::make();
    $migration = ProjectMigration::factory()->published(1)->create(['project_id' => $setup['project']->id]);

    Livewire::actingAs($setup['developer'])->test(MigrationShow::class, ['project' => $setup['project'], 'migration' => $migration])
        ->assertSee('Withdraw')
        ->call('withdraw')
        ->assertHasNoErrors()
        ->assertSee('is withdrawn')
        ->assertDontSee('wire:click="withdraw"', escape: false);

    expect($migration->refresh()->status)->toBe(ProjectMigrationStatus::Withdrawn);
});

test('a migration of another project or team answers 404', function () {
    $setup = MigrationUiWorld::make();
    $foreign = MigrationProject::factory()->create();
    $foreignMigration = ProjectMigration::factory()->published(1)->create(['project_id' => $foreign->id]);
    $mine = ProjectMigration::factory()->published(1)->create(['project_id' => $setup['project']->id]);

    $this->actingAs($setup['dba'])->get(route('migrations.show', ['project' => $foreign->id, 'migration' => $foreignMigration->id]))->assertNotFound();
    $this->actingAs($setup['dba'])->get(route('migrations.create', $foreign))->assertNotFound();
    // The migration number belongs to another project.
    $this->actingAs($setup['dba'])->get(route('migrations.show', ['project' => $setup['project']->id, 'migration' => $foreignMigration->id]))->assertNotFound();
    $this->actingAs($setup['dba'])->get(route('migrations.show', ['project' => $setup['project']->id, 'migration' => $mine->id]))->assertOk();
});

test('the editor page renders the two editors and the form fields', function () {
    $setup = MigrationUiWorld::make();

    $this->actingAs($setup['developer'])->get(route('migrations.create', $setup['project']))
        ->assertOk()
        ->assertSee('New migration')
        ->assertSee('Up script')
        ->assertSee('Down script')
        ->assertSee('mountEditor($el, \'upSql\'', escape: false)
        ->assertSee('Check with guard')
        ->assertSee('Save draft')
        ->assertSee('Publish');
});

test('an open migration page stops rendering once the user is no longer a member of the project\'s team', function () {
    $setup = MigrationUiWorld::make();
    $migration = ProjectMigration::factory()->published(1)->create(['project_id' => $setup['project']->id]);
    $other = Team::factory()->create();
    $other->users()->attach($setup['auditor'], ['role' => 'auditor']);

    $component = Livewire::actingAs($setup['auditor'])->test(MigrationShow::class, ['project' => $setup['project'], 'migration' => $migration]);

    $setup['team']->users()->detach($setup['auditor']);
    // A real request loads the user afresh; the test reuses one instance.
    $setup['auditor']->unsetRelation('teams');
    session(['current_team_id' => $other->id]);

    $component->call('$refresh')->assertForbidden();
});

test('the editor\'s result state cannot be set from the browser', function () {
    $setup = MigrationUiWorld::make();

    $component = editorOn($setup, 'developer');

    expect(fn () => $component->set('txMode', 'bogus'))->toThrow(CannotUpdateLockedPropertyException::class);
    expect(fn () => $component->set('checked', true))->toThrow(CannotUpdateLockedPropertyException::class);
    expect(fn () => $component->set('migrationId', 1))->toThrow(CannotUpdateLockedPropertyException::class);
});
