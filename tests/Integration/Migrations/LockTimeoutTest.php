<?php

/*
 * A migration statement that has to wait for a table lock gives up after
 * QUERYPROXY_MIGRATION_LOCK_TIMEOUT (ADR-031, K12), and the step fails cleanly
 * instead of queueing every reader behind a waiting ALTER for as long as the
 * server's default (a year, for a MySQL metadata lock). Another session holds
 * the table while the migration runs; the migration must come back within the
 * timeout plus two seconds.
 *
 * Group "integration"; skipped without QUERYPROXY_IT_* (PostgreSQL, MySQL, MariaDB).
 */

use App\Enums\DbDriver;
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
    if (isset($this->blocker) && $this->blocker->transactionLevel() > 0) {
        $this->blocker->rollBack();
    }

    if (isset($this->it)) {
        $this->it->stop();
    }
});

/** What the server says when a statement gave up waiting for a lock. */
function itMigrationLockMessage(): string
{
    return IntegrationTarget::driver() === DbDriver::Pgsql ? '/lock timeout/i' : '/lock wait timeout exceeded/i';
}

test('an ALTER that waits for a table lock fails within the lock timeout and locks the target', function () {
    $w = $this->world;

    config(['queryproxy.migrations.lock_timeout' => 1]);

    $w->publish('ALTER TABLE {items} ADD COLUMN extra INT');

    // Another session holds the table: an exclusive lock on PostgreSQL, an open
    // transaction that read it (a metadata lock) on MySQL and MariaDB.
    $this->blocker = $this->it->session('blocker');
    $items = $this->it->table('items');
    $this->blocker->beginTransaction();

    if (IntegrationTarget::driver() === DbDriver::Pgsql) {
        $this->blocker->unprepared("LOCK TABLE {$items} IN ACCESS EXCLUSIVE MODE");
    } else {
        $this->blocker->select("SELECT * FROM {$items}");
    }

    $started = microtime(true);
    $run = $w->apply();
    $seconds = microtime(true) - $started;

    $step = $w->step($run, 1);

    expect($seconds)->toBeLessThan(3.0)
        ->and($run->status)->toBe(MigrationRunStatus::Failed)
        ->and($step->status)->toBe(MigrationStepStatus::NotApplied)
        ->and($step->statements->first()->error_message)->toMatch(itMigrationLockMessage())
        ->and($w->target->fresh()->state)->toBe(MigrationTargetState::Locked);

    // The blocker let go; nothing was left half done on the table.
    $this->blocker->rollBack();

    expect($this->it->admin()->select("SELECT * FROM {$items}"))->toHaveCount(5)
        ->and(collect($this->it->admin()->select("SELECT * FROM {$items}"))->first())->not->toHaveProperty('extra');
});
