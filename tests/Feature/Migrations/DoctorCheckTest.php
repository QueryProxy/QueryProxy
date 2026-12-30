<?php

use App\Enums\MigrationStepStatus;
use App\Jobs\ApplyMigrationStep;
use App\Models\MigrationStep;
use App\Services\Doctor\CheckResult;
use App\Services\Doctor\Checks\MigrationWorkerCheck;
use App\Services\Doctor\CheckStatus;
use App\Services\Migrations\MigrationReaper;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/*
 * The `migration_worker` check of queryproxy:doctor: the migration worker (judged
 * by its queue), the reaper (by its heartbeat) and the migration a restart would
 * cut. With the array cache of the tests the reaper part is left out; the
 * heartbeat tests switch to the database cache.
 */

beforeEach(function () {
    $this->freezeSecond();
    config(['queryproxy.migrations.enabled' => true]);
});

function migrationWorkerResult(): CheckResult
{
    return (new MigrationWorkerCheck)->run();
}

/** The check as the command reports it. */
function migrationWorkerReport(): array
{
    Artisan::call('queryproxy:doctor', ['--json' => true]);

    return collect(json_decode(Artisan::output(), true)['checks'])->firstWhere('check', 'migration_worker');
}

/** A job on the migrations queue that has waited longer than the grace period. */
function staleMigrationJob(): void
{
    ApplyMigrationStep::dispatch(MigrationStep::factory()->create());

    test()->travel(MigrationWorkerCheck::GRACE + 1)->seconds();
}

test('Migration doctor: the command skips the check while the feature is off', function () {
    config(['queryproxy.migrations.enabled' => false]);
    MigrationStep::factory()->status(MigrationStepStatus::Running)->create();

    expect(migrationWorkerReport()['status'])->toBe('skip');
});

test('Migration doctor: the command reports the check when the feature is on', function () {
    expect(migrationWorkerReport()['status'])->toBe('ok');
});

test('Migration doctor: a job that nobody picks up means no migration worker', function () {
    ApplyMigrationStep::dispatch(MigrationStep::factory()->create());

    expect(migrationWorkerResult()->status)->toBe(CheckStatus::Ok);

    $this->travel(MigrationWorkerCheck::GRACE + 1)->seconds();
    $result = migrationWorkerResult();

    expect($result->status)->toBe(CheckStatus::Warn)
        ->and($result->message)->toContain('1 migration job(s) have waited', 'no migration worker seems to be running');
});

test('Migration doctor: jobs waiting behind a running migration are not a missing worker', function () {
    staleMigrationJob();
    MigrationStep::factory()->status(MigrationStepStatus::Running)->create(['lease_expires_at' => now()->addMinute()]);

    $result = migrationWorkerResult();

    expect($result->status)->toBe(CheckStatus::Warn)
        ->and($result->message)->toContain('1 migration(s) running', 'interrupts them')
        ->not->toContain('have waited');
});

test('Migration doctor: a step whose lease ran out does not stand for a live worker', function () {
    staleMigrationJob();
    MigrationStep::factory()->status(MigrationStepStatus::Committing)->create(['lease_expires_at' => now()->subSecond()]);

    // Nothing is left to interrupt, so the operator is not warned off restarting the worker.
    expect(migrationWorkerResult()->message)->toContain('have waited', '1 migration(s) were interrupted')
        ->not->toContain('migration(s) running');
});

test('Migration doctor: an ok result says what it could not tell', function () {
    expect(migrationWorkerResult()->message)
        ->toContain('an idle queue does not show that a migration worker is up', 'The reaper was not checked: the array cache');

    config(['cache.default' => 'database']);
    $this->artisan('migrations:reap')->assertSuccessful();

    expect(migrationWorkerResult()->message)
        ->toContain('an idle queue does not show')
        ->not->toContain('reaper was not checked');
});

test('Migration doctor: a job just picked up shows a worker, one reserved long ago does not', function () {
    staleMigrationJob();
    ApplyMigrationStep::dispatch(MigrationStep::factory()->create());
    $newest = DB::table('jobs')->max('id');

    DB::table('jobs')->where('id', $newest)->update(['reserved_at' => now()->getTimestamp()]);
    expect(migrationWorkerResult()->status)->toBe(CheckStatus::Ok);

    DB::table('jobs')->where('id', $newest)->update(['reserved_at' => now()->subHour()->getTimestamp()]);
    expect(migrationWorkerResult()->message)->toContain('1 migration job(s) have waited');
});

test('Migration doctor: the reaper heartbeat tells a running reaper from a stopped one', function () {
    config(['cache.default' => 'database']);

    expect(migrationWorkerResult()->message)->toContain('No migration reaper heartbeat');

    $this->artisan('migrations:reap')->assertSuccessful();
    $this->travel(MigrationReaper::HEARTBEAT_STALE_AFTER)->seconds();

    expect(migrationWorkerResult()->status)->toBe(CheckStatus::Ok);

    $this->travel(1)->seconds();
    $result = migrationWorkerResult();

    expect($result->status)->toBe(CheckStatus::Warn)
        ->and($result->message)->toContain('last migration reaper pass finished 181s ago');
});

test('Migration doctor: a heartbeat that cannot be written does not fail the reaper pass', function () {
    config(['cache.default' => 'database']);
    Schema::drop('cache');
    Log::spy();

    $this->artisan('migrations:reap')->expectsOutputToContain('Settled 0 step(s)')->assertSuccessful();

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message) => str_contains($message, 'heartbeat'));
});

test('Migration doctor: a missing queue table fails the check', function () {
    Schema::drop('jobs');

    expect(migrationWorkerResult()->status)->toBe(CheckStatus::Fail);
});
