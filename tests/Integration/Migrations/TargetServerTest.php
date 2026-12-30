<?php

/*
 * What a real pgsql server is asked before it becomes a migration target, and
 * again before a run (ADR-031, K-8). PostgreSQL is accepted; CockroachDB and
 * YugabyteDB (QUERYPROXY_IT_FLAVOR) are refused, and a target that points at
 * one anyway is not locked by the refused run.
 *
 * Group "integration"; skipped without QUERYPROXY_IT_* or on another driver.
 */

use App\Enums\DbDriver;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationTargetState;
use App\Models\MigrationProject;
use App\Services\Migrations\MigrationProjectService;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\Integration\IntegrationTarget;
use Tests\Integration\Migrations\MigrationItWorld;

beforeEach(function () {
    if (! IntegrationTarget::configured()) {
        IntegrationTarget::failIfRequired('the server is not configured.');
        $this->markTestSkipped(IntegrationTarget::SKIP_MESSAGE);
    }

    if (IntegrationTarget::driver() !== DbDriver::Pgsql) {
        $this->markTestSkipped('The pgsql driver only.');
    }

    Notification::fake();

    $this->it = IntegrationTarget::start();
    $this->world = MigrationItWorld::make($this->it);
    $this->project = MigrationProject::factory()->create(['team_id' => $this->it->team->id]);
});

afterEach(function () {
    if (isset($this->it)) {
        $this->it->stop();
    }
});

test('a PostgreSQL server becomes a target', function () {
    if (IntegrationTarget::flavor() !== '') {
        $this->markTestSkipped('PostgreSQL only.');
    }

    app(MigrationProjectService::class)->addTarget($this->project, $this->it->connection(), $this->world->dba);

    expect($this->project->targets()->count())->toBe(1);
});

test('a server that does not answer does not become a target', function () {
    $connection = $this->it->connection(['port' => 1]);

    expect(fn () => app(MigrationProjectService::class)->addTarget($this->project, $connection, $this->world->dba))
        ->toThrow(ValidationException::class, 'the server could not be reached')
        ->and($this->project->targets()->count())->toBe(0);
});

test('a wrong password does not add a target and is told as a refused login', function () {
    if (IntegrationTarget::flavor() !== '') {
        $this->markTestSkipped('PostgreSQL only: the test clusters of the other systems let every password in.');
    }

    $connection = $this->it->connection(['password' => 'not-the-password']);

    expect(fn () => app(MigrationProjectService::class)->addTarget($this->project, $connection, $this->world->dba))
        ->toThrow(ValidationException::class, 'the server refused the login')
        ->and($this->project->targets()->count())->toBe(0);
});

test('CockroachDB and YugabyteDB are refused as a target', function () {
    if (IntegrationTarget::flavor() === '') {
        $this->markTestSkipped('CockroachDB and YugabyteDB only.');
    }

    expect(fn () => app(MigrationProjectService::class)->addTarget($this->project, $this->it->connection(), $this->world->dba))
        ->toThrow(ValidationException::class, 'CockroachDB and YugabyteDB targets are not supported for migrations.')
        ->and($this->project->targets()->count())->toBe(0);
});

test('a run on such a server sends nothing and does not lock the target', function () {
    if (IntegrationTarget::flavor() === '') {
        $this->markTestSkipped('CockroachDB and YugabyteDB only.');
    }

    // The target row is written directly, as if the connection was pointed here after it was added.
    $w = $this->world;
    $w->publish('CREATE TABLE {m1} (id INT NOT NULL PRIMARY KEY)');

    $run = $w->apply();
    $target = $w->target->fresh();

    expect($run->status)->toBe(MigrationRunStatus::Failed)
        ->and($w->step($run, 1)->status)->toBe(MigrationStepStatus::NotApplied)
        ->and($w->step($run, 1)->error_message)->toBe('CockroachDB and YugabyteDB targets are not supported for migrations.')
        ->and($this->it->tableExists('m1'))->toBeFalse()
        ->and($target->state)->toBe(MigrationTargetState::Ready)
        ->and($target->active_run_id)->toBeNull();
});
