<?php

/*
 * A migration that fails on a real target locks it; a dba withdraws it, the
 * lock goes and what comes after it applies (ADR-031).
 *
 * Group "integration"; skipped without QUERYPROXY_IT_*, on SQL Server and on
 * the systems migrations do not support.
 */

use App\Enums\DbDriver;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationTargetState;
use App\Services\Migrations\MigrationAuthoringService;
use Illuminate\Support\Facades\Notification;
use Tests\Integration\IntegrationTarget;
use Tests\Integration\Migrations\MigrationItWorld;

beforeEach(function () {
    if (! IntegrationTarget::configured()) {
        IntegrationTarget::failIfRequired('the server is not configured.');
        $this->markTestSkipped(IntegrationTarget::SKIP_MESSAGE);
    }

    if (IntegrationTarget::driver() === DbDriver::Sqlsrv || IntegrationTarget::flavor() !== '') {
        $this->markTestSkipped('PostgreSQL, MySQL and MariaDB only.');
    }

    Notification::fake();

    $this->it = IntegrationTarget::start();
    $this->world = MigrationItWorld::make($this->it);
});

afterEach(function () {
    if (isset($this->it)) {
        $this->it->stop();
    }
});

test('a faulty migration is withdrawn, the target is unlocked and the next one applies', function () {
    $w = $this->world;
    $faulty = $w->publish('ALTER TABLE {m1} ADD COLUMN note INT');
    $w->publish('CREATE TABLE {m2} (id INT NOT NULL PRIMARY KEY)');

    $failed = $w->apply();

    expect($failed->status)->toBe(MigrationRunStatus::Failed)
        ->and($w->step($failed, 1)->status)->toBe(MigrationStepStatus::NotApplied)
        ->and($w->target->fresh()->state)->toBe(MigrationTargetState::Locked);

    app(MigrationAuthoringService::class)->withdraw($faulty, $w->dba);

    expect($w->target->fresh()->state)->toBe(MigrationTargetState::Ready)
        ->and($w->pending())->toBe([2]);

    $run = $w->apply();

    expect($run->status)->toBe(MigrationRunStatus::Succeeded)
        ->and([$run->from_sequence, $run->to_sequence])->toBe([2, 2])
        ->and($w->ledger())->toBe([2])
        ->and($this->it->tableExists('m2'))->toBeTrue();
});

test('two faulty migrations in a row are withdrawn one after the other and the corrected one applies', function () {
    $w = $this->world;
    $first = $w->publish('ALTER TABLE {m1} ADD COLUMN note INT');
    $second = $w->publish('ALTER TABLE {m2} ADD COLUMN note INT');
    $authoring = app(MigrationAuthoringService::class);

    // The run covers both; the second is never started and its step stays pending.
    $run = $w->apply();

    expect($w->step($run, 1)->status)->toBe(MigrationStepStatus::NotApplied)
        ->and($w->step($run, 2)->status)->toBe(MigrationStepStatus::Pending);

    $authoring->withdraw($first, $w->dba);
    $run = $w->apply();

    expect($w->step($run, 2)->status)->toBe(MigrationStepStatus::NotApplied)
        ->and($w->target->fresh()->state)->toBe(MigrationTargetState::Locked);

    $authoring->withdraw($second, $w->dba);

    expect($w->target->fresh()->state)->toBe(MigrationTargetState::Ready);

    $w->publish('CREATE TABLE {m3} (id INT NOT NULL PRIMARY KEY)');
    $run = $w->apply();

    expect($run->status)->toBe(MigrationRunStatus::Succeeded)
        ->and($w->ledger())->toBe([3])
        ->and($w->target->fresh()->state)->toBe(MigrationTargetState::Ready)
        ->and($this->it->tableExists('m3'))->toBeTrue();
});
