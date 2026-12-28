<?php

/*
 * What a real PostgreSQL, MySQL or MariaDB says when it refuses a statement of
 * a migration comes with the statement: Laravel appends it, and PostgreSQL
 * quotes its line. Neither may reach the stored message or the audit log, which
 * an auditor reads. A value the server names on its own stays under the masking
 * rules (ADR-014).
 *
 * Group "integration"; skipped without QUERYPROXY_IT_* or on another driver.
 */

use App\Enums\DbDriver;
use App\Enums\MigrationRunStatus;
use App\Models\AuditLog;
use Illuminate\Support\Facades\Notification;
use Tests\Integration\IntegrationTarget;
use Tests\Integration\Migrations\MigrationItWorld;

beforeEach(function () {
    if (! IntegrationTarget::configured()) {
        IntegrationTarget::failIfRequired('the server is not configured.');
        $this->markTestSkipped(IntegrationTarget::SKIP_MESSAGE);
    }

    if (! in_array(IntegrationTarget::driver(), [DbDriver::Pgsql, DbDriver::Mysql, DbDriver::Mariadb], true) || IntegrationTarget::flavor() !== '') {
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

test('the message of a refused statement does not repeat the statement', function (string $refused, string $kept) {
    $w = $this->world;
    $w->publish("CREATE TABLE {m1} (id INT NOT NULL PRIMARY KEY, code VARCHAR(40) NOT NULL UNIQUE); INSERT INTO {m1} VALUES (1, 'orchid-lantern')");
    $w->publish($refused);

    $run = $w->apply();
    $step = $w->step($run, 2);

    expect($run->status)->toBe(MigrationRunStatus::Failed)
        ->and($step->error_message)->toStartWith('SQLSTATE[')
        ->and($step->error_message)->toContain($kept)
        ->and($step->error_message)->not->toContain('VALUES')
        ->and($step->error_message)->not->toContain('SQL:')
        ->and($step->error_message)->not->toContain('LINE 1')
        ->and($step->error_message)->not->toContain('second-literal')
        ->and($step->statements->first()->error_message)->toBe($step->error_message)
        ->and(AuditLog::where('action', 'migration_run.step_failed')->sole()->metadata['error'])->toBe($step->error_message);
})->with([
    // The literal is only in the statement: PostgreSQL quotes its line, Laravel appends it.
    'unknown column' => ["INSERT INTO {m1} (id, missing_col) VALUES (2, 'second-literal')", 'missing_col'],
    // The server names the duplicate itself; the other literal of the statement is not part of that.
    'duplicate key' => ["INSERT INTO {m1} (code, id) VALUES ('second-literal', 1)", 'uplicate'],
]);
