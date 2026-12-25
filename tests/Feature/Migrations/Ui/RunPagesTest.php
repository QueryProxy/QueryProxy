<?php

use App\Enums\MigrationRunKind;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStatementStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationStopMode;
use App\Enums\MigrationTargetState;
use App\Enums\MigrationTxMode;
use App\Livewire\Approvals\Index as ApprovalsIndex;
use App\Livewire\Migrations\ProjectShow;
use App\Livewire\Migrations\RunReview;
use App\Livewire\Migrations\RunShow;
use App\Models\MigrationRun;
use App\Models\MigrationStatementExecution;
use App\Models\MigrationStep;
use App\Services\Connections\DynamicConnectionFactory;
use App\Services\Execution\BackendCanceller;
use App\Services\Migrations\MigrationRunService;
use Livewire\Livewire;
use Tests\Support\MigrationLocks;
use Tests\Support\MigrationRunWorld;

/**
 * Requesting, reviewing, watching and stopping a run through the screens
 * (ADR-031). The rules behind them are tested in the service tests.
 */
beforeEach(function () {
    config(['queryproxy.migrations.enabled' => true]);

    $this->world = MigrationRunWorld::make();
    session(['current_team_id' => $this->world->team->id]);
});

/** A run in the given state with one step per migration of its range and the recorded statements of the first. */
function runInProgress(MigrationRunWorld $world, array $statements = [], MigrationRunStatus $status = MigrationRunStatus::Running, array $runAttributes = []): array
{
    $world->migrations[1]->forceFill(['up_sql' => 'CREATE TABLE a (id int); CREATE TABLE b (id int); CREATE TABLE c (id int)'])->save();

    $run = $world->pendingRun(from: 1, to: 3);
    $run->forceFill(['status' => $status, 'reviewed_by' => $world->dba->id, 'started_at' => now()->subSeconds(75), ...$runAttributes])->save();
    $world->target->forceFill(['state' => MigrationTargetState::Running])->save();

    $steps = [];

    foreach ([1, 2, 3] as $sequence) {
        $steps[$sequence] = MigrationStep::factory()->create([
            'run_id' => $run->id,
            'migration_id' => $world->migrations[$sequence]->id,
            'sequence' => $sequence,
            'tx_mode' => MigrationTxMode::Transactional,
            'status' => $sequence === 1 && $status === MigrationRunStatus::Running ? MigrationStepStatus::Running : MigrationStepStatus::Pending,
            'started_at' => $sequence === 1 && $status === MigrationRunStatus::Running ? now()->subSeconds(70) : null,
        ]);
    }

    foreach ($statements as $ordinal => $statementStatus) {
        $statement = new MigrationStatementExecution;
        $statement->forceFill([
            'step_id' => $steps[1]->id,
            'ordinal' => $ordinal,
            'status' => $statementStatus,
            'affected_rows' => $statementStatus === MigrationStatementStatus::Succeeded ? 1234 : null,
            'duration_ms' => $statementStatus === MigrationStatementStatus::Succeeded ? 450 : null,
            'started_at' => now()->subSeconds(30),
        ])->save();
    }

    return [$run->refresh(), $steps];
}

/*
| Requesting from the project page
*/

test('a developer without a write grant is offered neither apply nor roll back and cannot smuggle them in', function () {
    MigrationLocks::applyThrough($this->world, 1);

    Livewire::actingAs($this->world->reader)->test(ProjectShow::class, ['project' => $this->world->project])
        ->assertDontSeeHtml('wire:click="openApply(')
        ->assertDontSeeHtml('wire:click="openRollback(')
        ->call('openApply', $this->world->target->id)
        ->assertForbidden();

    Livewire::actingAs($this->world->auditor)->test(ProjectShow::class, ['project' => $this->world->project])
        ->assertDontSeeHtml('wire:click="openApply(')
        ->call('openRollback', $this->world->target->id)
        ->assertForbidden();

    expect(MigrationRun::where('status', MigrationRunStatus::Pending)->exists())->toBeFalse();
});

test('a developer with a write grant requests an apply up to a chosen migration', function () {
    $component = Livewire::actingAs($this->world->writer)->test(ProjectShow::class, ['project' => $this->world->project])
        ->assertSeeHtml('wire:click="openApply(')
        ->assertDontSeeHtml('wire:click="openRollback(')
        ->call('openApply', $this->world->target->id)
        ->assertSet('applyThrough', '3')
        ->assertSee('Apply through')
        ->set('applyThrough', '2')
        ->set('runNote', 'first two only')
        ->call('requestApply')
        ->assertHasNoErrors();

    $run = MigrationRun::sole();

    expect([$run->from_sequence, $run->to_sequence, $run->note, $run->status])
        ->toBe([1, 2, 'first two only', MigrationRunStatus::Pending]);
    $component->assertRedirect(route('migrations.runs.show', $run));
    expect(session('run-status'))->toContain('waiting for a DBA');

    Livewire::actingAs($this->world->writer)->test(ProjectShow::class, ['project' => $this->world->project])
        ->assertSee('#'.$run->id)
        ->assertDontSeeHtml('wire:click="openApply(');
});

test('a rollback of the migration applied last is requested from the project page', function () {
    MigrationLocks::applyThrough($this->world, 2);

    Livewire::actingAs($this->world->dba)->test(ProjectShow::class, ['project' => $this->world->project])
        ->call('openRollback', $this->world->target->id)
        ->assertSee('Request rollback')
        ->call('requestRollback')
        ->assertHasNoErrors();

    $run = MigrationRun::where('kind', MigrationRunKind::Rollback)->sole();

    expect([$run->from_sequence, $run->to_sequence, $run->status])->toBe([2, 2, MigrationRunStatus::Pending]);
});

test('a rollback form that names a migration which is no longer last is shown again, not sent', function () {
    MigrationLocks::applyThrough($this->world, 1);

    $component = Livewire::actingAs($this->world->dba)->test(ProjectShow::class, ['project' => $this->world->project])
        ->call('openRollback', $this->world->target->id)
        ->assertSee('down script of migration #1')
        ->set('runNote', 'undo number one');

    // Another run applies migration 2 while the form is open.
    $other = MigrationRun::factory()->create([
        'project_id' => $this->world->project->id,
        'connection_id' => $this->world->connection->id,
        'status' => MigrationRunStatus::Succeeded,
    ]);
    MigrationStep::factory()->applied()->create(['run_id' => $other->id, 'migration_id' => $this->world->migrations[2]->id, 'sequence' => 2]);

    $component->call('requestRollback')
        ->assertHasErrors(['migration'])
        ->assertSee('changed; look at it again')
        ->assertSee('down script of migration #2')
        ->assertSet('runNote', '');

    expect(MigrationRun::where('kind', MigrationRunKind::Rollback)->exists())->toBeFalse();

    $component->call('requestRollback')->assertHasNoErrors();

    expect(MigrationRun::where('kind', MigrationRunKind::Rollback)->sole()->from_sequence)->toBe(2);
});

test('the project page warns while a migration runs on a target', function () {
    Livewire::actingAs($this->world->dba)->test(ProjectShow::class, ['project' => $this->world->project])
        ->assertDontSee('A migration is running.');

    runInProgress($this->world);

    Livewire::actingAs($this->world->dba)->test(ProjectShow::class, ['project' => $this->world->project])
        ->assertSee('A migration is running.');
});

/*
| Approval queue and review screen
*/

test('a dba approves a run from the queue', function () {
    $run = $this->world->pendingRun(from: 1, to: 2);

    Livewire::actingAs($this->world->dba)->test(ApprovalsIndex::class)
        ->assertSee('Migration runs · 1')
        ->call('showTab', 'migrations')
        ->assertSee('Run #'.$run->id)
        ->assertSee($this->world->migrations[1]->up_sql)
        ->assertSee($this->world->migrations[2]->up_sql)
        ->assertSeeHtml('wire:click="approveRun('.$run->id.')"')
        ->call('approveRun', $run->id)
        ->assertHasNoErrors()
        ->assertSee('approved and queued');

    expect($run->refresh()->status)->toBe(MigrationRunStatus::Queued)
        ->and($run->reviewed_by)->toBe($this->world->dba->id)
        ->and($this->world->dispatcher->dispatched)->toHaveCount(1);
});

test('the requester is offered no approval of their own run, in the queue or on the review screen', function () {
    $run = $this->world->pendingRun($this->world->dba);

    Livewire::actingAs($this->world->dba)->test(ApprovalsIndex::class)
        ->call('showTab', 'migrations')
        ->assertSee('a second DBA has to decide')
        ->assertDontSeeHtml('wire:click="approveRun(')
        ->assertDontSeeHtml('wire:click="startRunOverride(')
        ->call('approveRun', $run->id)
        ->assertForbidden();

    Livewire::actingAs($this->world->dba)->test(RunReview::class, ['run' => $run])
        ->assertSee('a second DBA has to decide')
        ->assertDontSeeHtml('wire:click="approve"')
        ->assertDontSeeHtml('wire:submit="approve"')
        ->assertSee('Cancel request')
        ->call('approve')
        ->assertForbidden();

    expect($run->refresh()->status)->toBe(MigrationRunStatus::Pending);
});

test('a run with scripts too long for the queue is decided on the review screen', function () {
    $this->world->migrations[1]->forceFill(['up_sql' => 'SELECT '.str_repeat('1, ', 8000).'1'])->save();
    $run = $this->world->pendingRun();

    Livewire::actingAs($this->world->dba)->test(ApprovalsIndex::class)
        ->call('showTab', 'migrations')
        ->assertSee('too long to read here')
        ->assertDontSeeHtml('wire:click="approveRun(')
        ->assertSee('Review scripts');
});

test('the queue card shows everything a reviewer must read before approving there', function () {
    $this->world->migrations[1]->forceFill(['timeout_seconds' => 90])->save();
    $this->world->migrations[2]->forceFill(['down_sql' => null])->save();
    $this->world->pendingRun(from: 1, to: 2);

    Livewire::actingAs($this->world->dba)->test(ApprovalsIndex::class)
        ->call('showTab', 'migrations')
        ->assertSee($this->world->migrations[1]->up_sql)
        ->assertSee('DROP TABLE t1')
        ->assertSee('runs on approval')
        ->assertSee('Timeout 90 s')
        ->assertSee('lock wait 5 s')
        ->assertSee('Transactional')
        ->assertSee('has no down script')
        ->assertSeeHtml('wire:click="approveRun(');
});

test('the queue card of a rollback shows both scripts and how the down script runs', function () {
    MigrationLocks::applyThrough($this->world, 1);
    $this->world->pendingRun(kind: MigrationRunKind::Rollback);

    Livewire::actingAs($this->world->dba)->test(ApprovalsIndex::class)
        ->call('showTab', 'migrations')
        ->assertSee($this->world->migrations[1]->up_sql)
        ->assertSee('DROP TABLE t1')
        ->assertSee('Transactional')
        ->assertSee('Timeout 3,600 s');
});

test('the queue card and the review screen of a retry say where it starts', function () {
    $this->world->connection->forceFill(['driver' => 'mysql'])->save();
    [$failed] = MigrationLocks::lock($this->world, statements: [1 => MigrationStatementStatus::Succeeded, 2 => MigrationStatementStatus::Failed]);
    $retry = app(MigrationRunService::class)->requestRetry($this->world->target, $this->world->otherDba);

    $screens = [
        Livewire::actingAs($this->world->dba)->test(ApprovalsIndex::class)->call('showTab', 'migrations'),
        Livewire::actingAs($this->world->dba)->test(RunReview::class, ['run' => $retry]),
    ];

    foreach ($screens as $screen) {
        $screen->assertSee('Retry of run #'.$failed->id)
            ->assertSee('resumes at statement 2')
            ->assertSee('MySQL runs one statement at a time');
    }
});

test('a down script too long for the queue keeps the approval on the review screen', function () {
    $this->world->migrations[1]->forceFill(['down_sql' => 'SELECT '.str_repeat('1, ', 8000).'1'])->save();
    $this->world->pendingRun();

    Livewire::actingAs($this->world->dba)->test(ApprovalsIndex::class)
        ->call('showTab', 'migrations')
        ->assertSee('too long to read here')
        ->assertDontSeeHtml('wire:click="approveRun(');
});

test('the queue rejects a run with a reason and frees the target', function () {
    $run = $this->world->pendingRun();

    Livewire::actingAs($this->world->dba)->test(ApprovalsIndex::class)
        ->call('showTab', 'migrations')
        ->call('startRunReject', $run->id)
        ->call('rejectRun')
        ->assertHasErrors(['runRejectionReason'])
        ->set('runRejectionReason', 'split it up')
        ->call('rejectRun')
        ->assertHasNoErrors();

    expect($run->refresh()->status)->toBe(MigrationRunStatus::Rejected)
        ->and($run->rejection_reason)->toBe('split it up')
        ->and($this->world->target->refresh()->active_run_id)->toBeNull();
});

test('the queue shows no run tab while migration management is off', function () {
    $run = $this->world->pendingRun();
    config(['queryproxy.migrations.enabled' => false]);

    Livewire::actingAs($this->world->dba)->test(ApprovalsIndex::class)
        ->assertDontSee('Migration runs')
        ->call('showTab', 'migrations')
        ->assertSet('tab', 'queries')
        ->call('approveRun', $run->id)
        ->assertNotFound();

    $this->actingAs($this->world->dba)->get('/approvals?tab=migrations')->assertOk()->assertDontSee('Migration runs');
});

test('the queue does not show or decide a run of another team', function () {
    $foreign = MigrationRunWorld::make();
    $run = $foreign->pendingRun();
    session(['current_team_id' => $this->world->team->id]);

    Livewire::actingAs($this->world->dba)->test(ApprovalsIndex::class)
        ->call('showTab', 'migrations')
        ->assertDontSee('Run #'.$run->id)
        ->assertSee('No migration runs waiting.');

    Livewire::actingAs($this->world->dba)->test(ApprovalsIndex::class)->call('approveRun', $run->id)->assertNotFound();

    expect($run->refresh()->status)->toBe(MigrationRunStatus::Pending);
});

test('the review screen shows both scripts, the transaction mode and the timeouts', function () {
    $this->world->migrations[1]->forceFill(['tx_mode' => MigrationTxMode::Transactional, 'timeout_seconds' => 90])->save();
    $run = $this->world->pendingRun();

    $this->actingAs($this->world->dba)->get(route('migrations.runs.review', $run))
        ->assertOk()
        ->assertSee($this->world->migrations[1]->up_sql)
        ->assertSee('DROP TABLE t1')
        ->assertSee('runs on approval')
        ->assertSee('Transactional')
        ->assertSee('Timeout 90 s')
        ->assertSee('lock wait 5 s')
        ->assertSee('Approve &amp; execute', escape: false);
});

test('an auditor reads the review screen with the literals redacted and no decision', function () {
    $this->world->migrations[1]->forceFill(['up_sql' => "UPDATE users SET email = 'secret@example.com' WHERE id = 7"])->save();
    $run = $this->world->pendingRun();

    $this->actingAs($this->world->auditor)->get(route('migrations.runs.review', $run))
        ->assertOk()
        ->assertSee('literals redacted')
        ->assertDontSee('secret@example.com')
        ->assertDontSee('Approve &amp; execute', escape: false)
        ->assertDontSee('Cancel request');
});

test('an override on the review screen needs a written reason', function () {
    $run = $this->world->pendingRun();

    Livewire::actingAs($this->world->admin)->test(RunReview::class, ['run' => $run])
        ->assertSee('Override reason')
        ->call('approve')
        ->assertHasErrors(['reason'])
        ->set('reason', 'on call, the dba is away')
        ->call('approve')
        ->assertHasNoErrors()
        ->assertRedirect(route('migrations.runs.show', $run));

    expect($run->refresh()->status)->toBe(MigrationRunStatus::Queued);
});

test('the override form of a run is reachable without a role in the current team, and only by who may review', function () {
    $run = $this->world->pendingRun();
    session()->forget('current_team_id');

    $this->actingAs($this->world->admin)->get(route('migrations.runs.override', $run))
        ->assertOk()
        ->assertSee('Override reason');

    config(['queryproxy.migrations.enabled' => false]);
    $this->actingAs($this->world->admin)->get(route('migrations.runs.override', $run))->assertNotFound();
});

test('a decision made elsewhere while the screen was open is told, not an error page', function () {
    $run = $this->world->pendingRun();
    $component = Livewire::actingAs($this->world->dba)->test(RunReview::class, ['run' => $run]);

    $run->forceFill(['status' => MigrationRunStatus::Cancelled])->save();

    $component->call('approve')->assertOk()->assertSee('already been decided');
});

test('a user of another team cannot open the run pages', function (string $route) {
    $run = $this->world->pendingRun();
    $foreign = MigrationRunWorld::make();

    $this->actingAs($foreign->dba)->get(route($route, $run))->assertForbidden();
})->with(['migrations.runs.show', 'migrations.runs.review', 'migrations.runs.override']);

/*
| Run page
*/

test('the run page shows the progress of the running step without touching the target', function () {
    $this->mock(DynamicConnectionFactory::class)->shouldNotReceive('make', 'connect', 'purge');
    [$run] = runInProgress($this->world, [1 => MigrationStatementStatus::Succeeded, 2 => MigrationStatementStatus::Started]);

    Livewire::actingAs($this->world->auditor)->test(RunShow::class, ['run' => $run])
        ->assertViewHas('position', 1)
        ->assertViewHas('statementOrdinal', 2)
        ->assertViewHas('statementTotal', 3)
        ->assertViewHas('affectedRows', 1234)
        ->assertSee('1 / 3')
        ->assertSee('2 / 3')
        ->assertSee('1m 15s')
        ->assertSee('1,234')
        ->assertSee('450 ms')
        ->assertSee('so far')
        ->assertSee('A migration is running.')
        ->assertSeeHtml('wire:poll.3s')
        ->assertDontSee('CREATE TABLE a')
        ->assertDontSee('Stop run');
});

test('a finished run stops polling and shows the error of the step that failed', function () {
    [$run, $step] = MigrationLocks::lock($this->world, statements: [1 => MigrationStatementStatus::Succeeded, 2 => MigrationStatementStatus::Failed]);
    $step->forceFill(['error_message' => 'relation already exists'])->save();

    Livewire::actingAs($this->world->writer)->test(RunShow::class, ['run' => $run])
        ->assertSee('relation already exists')
        ->assertSee('left the target locked')
        ->assertSee(route('migrations.targets.resolve', [$this->world->project, $this->world->target]))
        ->assertDontSeeHtml('wire:poll');
});

test('a pending run lists its migrations and offers review and cancel to the right people', function () {
    $run = $this->world->pendingRun(from: 1, to: 2);

    Livewire::actingAs($this->world->writer)->test(RunShow::class, ['run' => $run])
        ->assertSee($this->world->migrations[2]->title)
        ->assertSee('Waiting for a DBA')
        ->assertDontSee(route('migrations.runs.review', $run))
        ->call('cancel')
        ->assertHasNoErrors();

    expect($run->refresh()->status)->toBe(MigrationRunStatus::Cancelled);
});

test('the stop dialog says what stopping leaves behind on the engine of the target', function (string $driver, MigrationTxMode $txMode, string $afterText, string $killText) {
    $this->world->connection->forceFill(['driver' => $driver])->save();
    $this->world->migrations[1]->forceFill(['tx_mode' => $txMode])->save();
    [$run, $steps] = runInProgress($this->world, [1 => MigrationStatementStatus::Started]);
    $steps[1]->forceFill(['tx_mode' => $txMode])->save();

    Livewire::actingAs($this->world->writer)->test(RunShow::class, ['run' => $run])
        ->call('openStop')
        ->assertSeeHtml('role="dialog"')
        ->assertSee($afterText)
        ->assertSee($killText)
        ->call('closeStop')
        ->assertDontSeeHtml('role="dialog"');
})->with([
    'PostgreSQL transaction' => ['pgsql', MigrationTxMode::Transactional, 'then the transaction of this migration is rolled back', 'cancelled and the transaction of this migration is rolled back'],
    'PostgreSQL outside a transaction' => ['pgsql', MigrationTxMode::NonTransactional, 'so what it does stays', 'can leave an INVALID index'],
    'MySQL' => ['mysql', MigrationTxMode::PerStatement, 'Each statement commits on its own', 'recorded as unknown'],
]);

test('the requester stops a running run and can then only escalate to cancelling the statement', function () {
    [$run] = runInProgress($this->world);

    Livewire::actingAs($this->world->writer)->test(RunShow::class, ['run' => $run])
        ->call('openStop')
        ->call('stop', 'after_statement')
        ->assertHasNoErrors()
        ->assertSee('Stop requested')
        ->call('openStop')
        ->assertDontSeeHtml("wire:click=\"stop('after_statement')\"")
        ->assertSeeHtml("wire:click=\"stop('kill')\"")
        ->call('stop', 'after_statement')
        ->assertHasErrors(['stop'])
        ->call('stop', 'kill')
        ->assertHasNoErrors();

    expect($run->refresh()->stop_mode)->toBe(MigrationStopMode::Kill);
});

test('a retry says the target stays locked only while it runs the migration that was left unfinished', function (int $runningSequence, string $expected) {
    [$failed] = MigrationLocks::lock($this->world, txMode: MigrationTxMode::Transactional);
    [$run, $steps] = runInProgress($this->world, runAttributes: ['retry_of_run_id' => $failed->id]);

    if ($runningSequence === 2) {
        $steps[1]->forceFill(['status' => MigrationStepStatus::Applied])->save();
        $steps[2]->forceFill(['status' => MigrationStepStatus::Running])->save();
    }

    Livewire::actingAs($this->world->dba)->test(RunShow::class, ['run' => $run])
        ->call('openStop')
        ->assertSee($expected);
})->with([
    'the unfinished migration' => [1, 'the target stays locked, because this migration was left unfinished'],
    'a later migration of the retry' => [2, 'the target stays ready'],
]);

test('a cancel signal that did not reach the database is told and can be sent again', function () {
    $this->mock(BackendCanceller::class)->shouldReceive('cancel')->andReturnFalse();
    [$run, $steps] = runInProgress($this->world, [1 => MigrationStatementStatus::Started]);
    $steps[1]->forceFill(['backend_pid' => 4242])->save();

    Livewire::actingAs($this->world->dba)->test(RunShow::class, ['run' => $run])
        ->call('openStop')
        ->call('stop', 'kill')
        ->assertHasNoErrors()
        ->assertSee('did not reach the database')
        ->assertSeeHtml('wire:click="openStop"')
        ->call('openStop')
        ->assertSeeHtml("wire:click=\"stop('kill')\"")
        ->assertDontSeeHtml("wire:click=\"stop('after_statement')\"");
});

test('a message of the run page goes when the run moves on', function () {
    [$run] = runInProgress($this->world, status: MigrationRunStatus::Queued);
    session()->flash('run-status', "Run #{$run->id} is approved and queued.");

    $component = Livewire::actingAs($this->world->dba)->test(RunShow::class, ['run' => $run])
        ->assertSee('is approved and queued')
        ->call('$refresh')
        ->assertSee('is approved and queued');

    $run->forceFill(['status' => MigrationRunStatus::Failed])->save();

    $component->call('$refresh')->assertDontSee('is approved and queued');
});

test('a developer who did not request the run cannot stop it', function () {
    [$run] = runInProgress($this->world);

    Livewire::actingAs($this->world->reader)->test(RunShow::class, ['run' => $run])
        ->assertDontSee('Stop run')
        ->call('openStop')
        ->assertForbidden();

    Livewire::actingAs($this->world->reader)->test(RunShow::class, ['run' => $run])
        ->call('stop', 'after_statement')
        ->assertForbidden();

    expect($run->refresh()->stop_mode)->toBeNull();
});

test('stopping a run that ended while the page was open is a message', function () {
    [$run] = runInProgress($this->world);
    $component = Livewire::actingAs($this->world->writer)->test(RunShow::class, ['run' => $run])->call('openStop');

    $run->forceFill(['status' => MigrationRunStatus::Succeeded])->save();

    $component->call('stop', 'after_statement')->assertOk()->assertSee('no longer queued or running');
});

test('the run page stops answering when the feature is switched off', function () {
    [$run] = runInProgress($this->world);
    $component = Livewire::actingAs($this->world->writer)->test(RunShow::class, ['run' => $run]);

    config(['queryproxy.migrations.enabled' => false]);

    $component->call('openStop')->assertNotFound();
    $this->actingAs($this->world->writer)->get(route('migrations.runs.show', $run))->assertNotFound();
});
