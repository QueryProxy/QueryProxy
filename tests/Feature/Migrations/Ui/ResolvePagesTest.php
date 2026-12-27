<?php

use App\Enums\MigrationLockReason;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStatementStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationTargetState;
use App\Enums\ProjectMigrationStatus;
use App\Livewire\Migrations\MigrationShow;
use App\Livewire\Migrations\ProjectShow;
use App\Livewire\Migrations\TargetResolve;
use App\Models\MigrationRun;
use App\Services\Migrations\MigrationAuthoringService;
use Livewire\Livewire;
use Tests\Support\MigrationLocks;
use Tests\Support\MigrationRunWorld;

/**
 * A locked target through the screens (ADR-031, K-4). The rules of resolving
 * are tested in ResolutionServiceTest.
 */
beforeEach(function () {
    config(['queryproxy.migrations.enabled' => true]);

    $this->world = MigrationRunWorld::make();
    session(['current_team_id' => $this->world->team->id]);
    $this->parameters = ['project' => $this->world->project, 'target' => $this->world->target];
});

test('a developer sees why the target is locked but no way to resolve it; a dba does', function () {
    MigrationLocks::lock($this->world, statements: [1 => MigrationStatementStatus::Succeeded, 2 => MigrationStatementStatus::Failed]);

    foreach ([$this->world->writer, $this->world->auditor] as $user) {
        Livewire::actingAs($user)->test(TargetResolve::class, $this->parameters)
            ->assertSee('Locked: Failed')
            ->assertSee('Only a DBA of this team can resolve')
            ->assertDontSee('Mark as applied')
            ->assertDontSee('Request retry')
            ->assertDontSee('Unlock the target')
            ->call('markApplied')
            ->assertForbidden();

        Livewire::actingAs($user)->test(TargetResolve::class, $this->parameters)->call('retry')->assertForbidden();
        Livewire::actingAs($user)->test(TargetResolve::class, $this->parameters)->call('unlock')->assertForbidden();
    }

    Livewire::actingAs($this->world->dba)->test(TargetResolve::class, $this->parameters)
        ->assertSee('Mark as applied')
        ->assertSee('Request retry')
        ->assertSee('at statement 2')
        ->assertDontSee('Unlock the target');

    expect($this->world->target->refresh()->state)->toBe(MigrationTargetState::Locked);
});

test('the project page links a locked target to its page, by what the reader may do there', function () {
    MigrationLocks::lock($this->world);
    $url = route('migrations.targets.resolve', $this->parameters);

    Livewire::actingAs($this->world->dba)->test(ProjectShow::class, ['project' => $this->world->project])
        ->assertSee($url)
        ->assertSee('Resolve the lock of')
        ->assertDontSeeHtml('wire:click="openApply(');

    Livewire::actingAs($this->world->writer)->test(ProjectShow::class, ['project' => $this->world->project])
        ->assertSee($url)
        ->assertSee('View the lock of')
        ->assertDontSee('Resolve the lock of');

    $this->actingAs($this->world->writer)->get($url)->assertOk();
});

test('a dba marks the migration as applied and the target is ready again', function () {
    [, $step] = MigrationLocks::lock($this->world);

    Livewire::actingAs($this->world->dba)->test(TargetResolve::class, $this->parameters)
        ->set('markNote', 'checked the columns')
        ->call('markApplied')
        ->assertHasNoErrors()
        ->assertSee('is marked as applied')
        ->assertSee('not locked');

    expect($step->refresh()->status)->toBe(MigrationStepStatus::ResolvedApplied)
        ->and($this->world->target->refresh()->state)->toBe(MigrationTargetState::Ready);
});

test('a migration proven applied can only be unlocked', function () {
    MigrationLocks::lock($this->world, outcome: MigrationStepStatus::Applied, reason: MigrationLockReason::Interrupted);

    Livewire::actingAs($this->world->dba)->test(TargetResolve::class, $this->parameters)
        ->assertSee('Unlock the target')
        ->assertDontSee('Mark as applied')
        ->assertDontSee('Request retry')
        ->call('unlock')
        ->assertHasNoErrors();

    expect($this->world->target->refresh()->state)->toBe(MigrationTargetState::Ready);
});

test('a retry opens a run that waits for approval, and the lock can only be looked at meanwhile', function () {
    [$failed] = MigrationLocks::lock($this->world);

    $component = Livewire::actingAs($this->world->dba)->test(TargetResolve::class, $this->parameters)
        ->assertSet('retryThrough', '3')
        ->set('retryThrough', '2')
        ->call('retry')
        ->assertHasNoErrors();

    $retry = MigrationRun::where('retry_of_run_id', $failed->id)->sole();

    expect([$retry->from_sequence, $retry->to_sequence, $retry->status])->toBe([1, 2, MigrationRunStatus::Pending]);
    $component->assertRedirect(route('migrations.runs.show', $retry));

    Livewire::actingAs($this->world->dba)->test(TargetResolve::class, $this->parameters)
        ->assertSee('Retry run #'.$retry->id)
        ->assertDontSee('Mark as applied')
        ->assertDontSee('Request retry');
});

test('a lock that changed after the page was opened is not resolved blindly', function () {
    MigrationLocks::lock($this->world);
    $component = Livewire::actingAs($this->world->dba)->test(TargetResolve::class, $this->parameters);

    [, $newer] = MigrationLocks::lock($this->world);

    $component->call('markApplied')->assertHasErrors(['target'])->assertSee('lock of this target changed');

    expect($newer->refresh()->status)->toBe(MigrationStepStatus::Partial);
});

test('the lock page of a target from another project answers 404', function () {
    $foreign = MigrationRunWorld::make();
    session(['current_team_id' => $this->world->team->id]);

    $this->actingAs($this->world->dba)
        ->get(route('migrations.targets.resolve', ['project' => $this->world->project, 'target' => $foreign->target]))
        ->assertNotFound();
});

test('a migration that was not applied can be withdrawn from the lock page\'s link, and the button says what it unlocks', function () {
    MigrationLocks::lock($this->world, MigrationStepStatus::NotApplied);
    $migration = $this->world->migrations[1];
    $name = $this->world->connection->name;
    $page = ['project' => $this->world->project, 'migration' => $migration];

    Livewire::actingAs($this->world->dba)->test(TargetResolve::class, $this->parameters)
        ->assertSee('Withdraw the migration')
        ->assertSee(route('migrations.show', $page));

    Livewire::actingAs($this->world->dba)->test(MigrationShow::class, $page)
        ->assertSee("This also lifts the lock of: {$name}.")
        ->assertSee("Not applied, and locking {$name}.")
        ->call('withdraw')
        ->assertHasNoErrors()
        ->assertSee("Unlocked: {$name}.")
        ->assertDontSee('This also lifts the lock of');

    expect($migration->refresh()->status)->toBe(ProjectMigrationStatus::Withdrawn)
        ->and($this->world->target->refresh()->state)->toBe(MigrationTargetState::Ready);
});

test('a developer is neither offered the withdrawal of a locking migration nor allowed it', function () {
    MigrationLocks::lock($this->world, MigrationStepStatus::NotApplied);
    $page = ['project' => $this->world->project, 'migration' => $this->world->migrations[1]];

    Livewire::actingAs($this->world->writer)->test(TargetResolve::class, $this->parameters)
        ->assertDontSee('Withdraw the migration');

    Livewire::actingAs($this->world->writer)->test(MigrationShow::class, $page)
        ->assertDontSee('This also lifts the lock of')
        ->call('withdraw')
        ->assertHasErrors(['migration'])
        ->assertSee('resolve the lock first');

    expect($this->world->target->refresh()->state)->toBe(MigrationTargetState::Locked);
});

test('a lock that may have left something on the target offers no withdrawal', function () {
    MigrationLocks::lock($this->world, MigrationStepStatus::Partial);

    Livewire::actingAs($this->world->dba)->test(TargetResolve::class, $this->parameters)
        ->assertSee('Mark as applied')
        ->assertDontSee('Withdraw the migration');
});

test('the retry form offers the last migration of the interrupted run that is still pending', function (array $withdrawn, string $end) {
    MigrationLocks::lock($this->world, MigrationStepStatus::Partial);

    foreach ($withdrawn as $sequence) {
        app(MigrationAuthoringService::class)->withdraw($this->world->migrations[$sequence], $this->world->writer);
    }

    Livewire::actingAs($this->world->dba)->test(TargetResolve::class, $this->parameters)
        ->assertSet('retryThrough', $end)
        ->call('retry')
        ->assertHasNoErrors();

    expect(MigrationRun::query()->latest('id')->first()->to_sequence)->toBe((int) $end);
})->with([
    'the last one withdrawn' => [[3], '2'],
    'all that was left withdrawn' => [[2, 3], '1'],
]);

test('a withdrawal behind an open retry form moves its selection to what is still pending', function () {
    MigrationLocks::lock($this->world, MigrationStepStatus::Partial);

    $page = Livewire::actingAs($this->world->dba)->test(TargetResolve::class, $this->parameters)
        ->assertSet('retryThrough', '3');

    app(MigrationAuthoringService::class)->withdraw($this->world->migrations[3], $this->world->writer);

    // What the dba saw selected is not replaced without a word.
    $page->call('retry')
        ->assertHasErrors(['sequence'])
        ->assertSet('retryThrough', '2')
        ->call('retry')
        ->assertHasNoErrors();

    expect(MigrationRun::query()->latest('id')->first()->to_sequence)->toBe(2);
});

test('a chosen end of a retry that is still pending stays chosen', function () {
    MigrationLocks::lock($this->world, MigrationStepStatus::Partial);

    Livewire::actingAs($this->world->dba)->test(TargetResolve::class, $this->parameters)
        ->set('retryThrough', '1')
        ->assertSet('retryThrough', '1');
});
