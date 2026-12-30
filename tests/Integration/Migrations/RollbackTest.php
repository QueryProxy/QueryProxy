<?php

/*
 * A rollback run (ADR-031, Faz 07): the `down` script of the migration applied
 * last runs on the target, the migration leaves the ledger and is pending again;
 * a `down` that fails leaves it where it was and locks the target.
 *
 * Group "integration"; skipped without QUERYPROXY_IT_* (PostgreSQL, MySQL, MariaDB).
 */

use App\Enums\DbDriver;
use App\Enums\MigrationRunKind;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationTargetState;
use Illuminate\Support\Facades\Notification;
use Tests\Integration\IntegrationTarget;
use Tests\Integration\Migrations\MigrationItWorld;

beforeEach(function () {
    if (! IntegrationTarget::configured()) {
        IntegrationTarget::failIfRequired('the server is not configured.');
        $this->markTestSkipped(IntegrationTarget::SKIP_MESSAGE);
    }

    if (IntegrationTarget::flavor() !== '' || ! in_array(IntegrationTarget::driver(), [DbDriver::Pgsql, DbDriver::Mysql, DbDriver::Mariadb], true)) {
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

test('a rollback runs the down script, takes the migration out of the ledger and makes it pending again', function () {
    $w = $this->world;

    $w->publish('CREATE TABLE {m1} (id INT NOT NULL PRIMARY KEY)', 'DROP TABLE {m1}');
    $w->publish('CREATE TABLE {m2} (id INT NOT NULL PRIMARY KEY)', 'DROP TABLE {m2}');

    $apply = $w->apply();

    expect($apply->status)->toBe(MigrationRunStatus::Succeeded)
        ->and($w->ledger())->toBe([1, 2]);

    $rollback = $w->rollback();
    $step = $w->step($rollback, 2);

    expect($rollback->kind)->toBe(MigrationRunKind::Rollback)
        ->and($rollback->status)->toBe(MigrationRunStatus::Succeeded)
        ->and($step->status)->toBe(MigrationStepStatus::Applied)
        // Only the last migration was taken back.
        ->and($this->it->tableExists('m2'))->toBeFalse()
        ->and($this->it->tableExists('m1'))->toBeTrue()
        ->and($w->ledger())->toBe([1])
        ->and($w->pending())->toBe([2])
        ->and($w->step($apply, 2)->rolled_back_at)->not->toBeNull()
        ->and($w->target->fresh()->state)->toBe(MigrationTargetState::Ready);

    // Pending again: applying it puts a new step in the ledger.
    $again = $w->apply();

    expect($again->status)->toBe(MigrationRunStatus::Succeeded)
        ->and($w->ledger())->toBe([1, 2])
        ->and($this->it->tableExists('m2'))->toBeTrue();
});

test('a down script that fails leaves the migration in the ledger and locks the target', function () {
    $w = $this->world;

    $w->publish('CREATE TABLE {m1} (id INT NOT NULL PRIMARY KEY)', 'DROP TABLE {m9}');

    $w->apply();
    $rollback = $w->rollback();
    $step = $w->step($rollback, 1);

    expect($rollback->status)->toBe(MigrationRunStatus::Failed)
        ->and($step->status)->toBe(MigrationStepStatus::NotApplied)
        ->and($this->it->tableExists('m1'))->toBeTrue()
        ->and($w->ledger())->toBe([1])
        ->and($w->target->fresh()->state)->toBe(MigrationTargetState::Locked);
});
