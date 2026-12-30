<?php

use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationStopMode;
use App\Enums\MigrationTargetState;
use App\Jobs\ApplyMigrationStep;
use App\Livewire\Admin\Teams;
use App\Livewire\Connections\Index as Connections;
use App\Models\MigrationRun;
use App\Models\MigrationStep;
use App\Models\MigrationTarget;
use App\Models\User;
use App\Services\Approvals\MigrationRunApprovalService;
use App\Services\Metrics\MetricsExporter;
use App\Services\Migrations\MigrationBaselineService;
use App\Services\Migrations\MigrationChecksum;
use App\Services\Migrations\MigrationExecutor;
use App\Services\Migrations\MigrationReaper;
use App\Services\Migrations\MigrationRunService;
use App\Services\Migrations\MigrationStateMachine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\MigrationRunWorld;

/*
 * The migration metrics of /metrics (ADR-022, ADR-031): the run counter is
 * stored when a run reaches a final status, the two gauges are read from the
 * migration records at scrape time.
 */

beforeEach(function () {
    Notification::fake();
});

/** The non-zero run counters as /metrics shows them: status => value. */
function migrationRunCounts(): array
{
    preg_match_all('/^queryproxy_migration_runs_total\{status="(\w+)"\} ([1-9]\d*)$/m', app(MetricsExporter::class)->render(), $matches);

    return array_map('intval', array_combine($matches[1], $matches[2]));
}

/**
 * An approved run on a world's target: queued, its one step pending. The checksum
 * is the real one, so the executor gets past it.
 *
 * @return array{0: MigrationRunWorld, 1: MigrationRun, 2: MigrationStep}
 */
function countedRun(): array
{
    $world = MigrationRunWorld::make(1);
    $world->migrations[1]->forceFill(['checksum' => MigrationChecksum::ofMigration($world->migrations[1])])->save();

    $run = app(MigrationRunService::class)->requestApply($world->target, $world->writer);
    app(MigrationRunApprovalService::class)->approve($run, $world->dba);

    return [$world, $run->refresh(), $run->steps()->first()];
}

test('Migration metrics: every family is exposed at 0 before the first run', function () {
    $output = app(MetricsExporter::class)->render();

    expect($output)->toContain("# TYPE queryproxy_migration_runs_total counter\n")
        ->toContain("# TYPE queryproxy_migration_targets_locked gauge\n")
        ->toContain("# TYPE queryproxy_migration_running gauge\n")
        ->toContain("queryproxy_migration_targets_locked 0\n")
        ->toContain("queryproxy_migration_running 0\n");

    foreach (['succeeded', 'failed', 'stopped', 'rejected', 'cancelled'] as $status) {
        expect($output)->toContain("queryproxy_migration_runs_total{status=\"{$status}\"} 0\n");
    }
});

test('Migration metrics: a run that reaches a final status is counted once, however often the move is tried', function (MigrationRunStatus $from, MigrationRunStatus $to) {
    $run = MigrationRun::factory()->status($from)->create();
    $machine = app(MigrationStateMachine::class);

    expect($machine->transitionRun($run, $from, $to))->toBeTrue()
        ->and($machine->transitionRun($run, $from, $to))->toBeFalse()
        ->and(migrationRunCounts())->toBe([$to->value => 1]);
})->with([
    'succeeded' => [MigrationRunStatus::Running, MigrationRunStatus::Succeeded],
    'failed' => [MigrationRunStatus::Running, MigrationRunStatus::Failed],
    'stopped' => [MigrationRunStatus::Running, MigrationRunStatus::Stopped],
    'rejected' => [MigrationRunStatus::Pending, MigrationRunStatus::Rejected],
    'cancelled' => [MigrationRunStatus::Pending, MigrationRunStatus::Cancelled],
]);

test('Migration metrics: a run that is still open is not counted', function () {
    $run = MigrationRun::factory()->create();
    $machine = app(MigrationStateMachine::class);

    $machine->transitionRun($run, MigrationRunStatus::Pending, MigrationRunStatus::Approved);
    $machine->transitionRun($run, MigrationRunStatus::Approved, MigrationRunStatus::Queued);
    $machine->transitionRun($run, MigrationRunStatus::Queued, MigrationRunStatus::Running);

    expect(migrationRunCounts())->toBe([]);
});

test('Migration metrics: a rejected and a cancelled run are counted by the approval flow', function () {
    $approvals = app(MigrationRunApprovalService::class);

    $world = MigrationRunWorld::make(1);
    $approvals->reject(app(MigrationRunService::class)->requestApply($world->target, $world->writer), $world->dba, 'Not now');
    $approvals->cancel(app(MigrationRunService::class)->requestApply($world->target->fresh(), $world->writer), $world->writer);

    expect(migrationRunCounts())->toBe(['cancelled' => 1, 'rejected' => 1]);
});

test('Migration metrics: a run the executor refuses or stops is counted', function () {
    [, , $refused] = countedRun();
    $refused->migration->forceFill(['up_sql' => 'DROP TABLE users'])->save();
    app(MigrationExecutor::class)->execute($refused->fresh(), 'worker-a');

    [$world, $run, $stopped] = countedRun();
    $run->forceFill(['stop_requested_at' => now(), 'stop_mode' => MigrationStopMode::AfterStatement, 'stop_requested_by' => $world->dba->id])->save();
    app(MigrationExecutor::class)->execute($stopped, 'worker-a');

    expect(migrationRunCounts())->toBe(['failed' => 1, 'stopped' => 1]);
});

test('Migration metrics: a run the job failure hook settles is counted once, the reaper adds nothing', function () {
    [$world, $run, $step] = countedRun();
    $world->target->forceFill(['state' => MigrationTargetState::Running])->save();
    $run->forceFill(['status' => MigrationRunStatus::Running])->save();
    $step->forceFill(['status' => MigrationStepStatus::Running, 'worker_id' => ApplyMigrationStep::workerId(), 'lease_expires_at' => now()->addHour()])->save();

    (new ApplyMigrationStep($step))->failed(new RuntimeException('timeout'));
    app(MigrationReaper::class)->reap();

    expect($run->fresh()->status)->toBe(MigrationRunStatus::Failed)
        ->and(migrationRunCounts())->toBe(['failed' => 1]);
});

test('Migration metrics: a run of an orphaned step is counted when the reaper settles it', function () {
    [$world, $run, $step] = countedRun();
    $world->target->forceFill(['state' => MigrationTargetState::Running])->save();
    $run->forceFill(['status' => MigrationRunStatus::Running])->save();
    $step->forceFill(['status' => MigrationStepStatus::Running, 'worker_id' => 'dead-worker', 'lease_expires_at' => now()->subMinute()])->save();

    app(MigrationReaper::class)->reap();

    expect(migrationRunCounts())->toBe(['failed' => 1]);
});

test('Migration metrics: a baseline counts as succeeded, a refused one does not count', function () {
    $world = MigrationRunWorld::make(2);
    $baselines = app(MigrationBaselineService::class);

    expect(fn () => $baselines->baseline($world->target, 9, $world->dba))->toThrow(ValidationException::class)
        ->and(migrationRunCounts())->toBe([]);

    $baselines->baseline($world->target->fresh(), 2, $world->dba);

    expect(migrationRunCounts())->toBe(['succeeded' => 1]);
});

test('Migration metrics: a transition that rolls back is not counted', function () {
    $run = MigrationRun::factory()->status(MigrationRunStatus::Running)->create();

    try {
        DB::transaction(function () use ($run) {
            app(MigrationStateMachine::class)->transitionRun($run, MigrationRunStatus::Running, MigrationRunStatus::Failed);

            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }

    expect(migrationRunCounts())->toBe([]);
});

test('Migration metrics: a counter that cannot be written does not undo the transition', function () {
    $run = MigrationRun::factory()->status(MigrationRunStatus::Running)->create();
    Schema::drop('metric_samples');

    DB::transaction(fn () => app(MigrationStateMachine::class)->transitionRun($run, MigrationRunStatus::Running, MigrationRunStatus::Succeeded));

    expect($run->fresh()->status)->toBe(MigrationRunStatus::Succeeded);
});

test('Migration metrics: deleting the connection or the team does not lower the counter', function (string $deleted) {
    [$world, $run] = countedRun();
    $run->forceFill(['status' => MigrationRunStatus::Running])->save();
    app(MigrationStateMachine::class)->transitionRun($run, MigrationRunStatus::Running, MigrationRunStatus::Succeeded);

    $admin = User::factory()->create(['is_admin' => true]);

    if ($deleted === 'connection') {
        Livewire::actingAs($world->dba)->test(Connections::class)->call('deleteConnection', $world->connection->id);
    } else {
        Livewire::actingAs($admin)->test(Teams::class)->call('deleteTeam', $world->team->id);
    }

    expect(MigrationRun::query()->count())->toBe(0)
        ->and(migrationRunCounts())->toBe(['succeeded' => 1]);
})->with(['connection', 'team']);

test('Migration metrics: the gauges count locked targets and the migrations being executed', function () {
    MigrationTarget::factory()->count(2)->locked()->create();
    MigrationTarget::factory()->create();

    foreach ([MigrationStepStatus::Running, MigrationStepStatus::Committing, MigrationStepStatus::Pending, MigrationStepStatus::Applied] as $status) {
        MigrationStep::factory()->status($status)->create();
    }

    $output = app(MetricsExporter::class)->render();

    expect($output)->toContain("queryproxy_migration_targets_locked 2\n")
        ->toContain("queryproxy_migration_running 2\n");
});

test('Migration metrics: a gauge that cannot be read is left out, not reported as 0', function () {
    foreach (['migration_statement_executions', 'migration_targets', 'migration_steps'] as $table) {
        Schema::drop($table);
    }

    $output = app(MetricsExporter::class)->render();

    expect($output)->not->toContain('queryproxy_migration_targets_locked')
        ->not->toContain('queryproxy_migration_running')
        ->toContain('# TYPE queryproxy_requests_total counter');
});
