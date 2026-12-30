<?php

/*
 * A DDL request against a table another session is using (Faz 16, finding K-7):
 * on MySQL and MariaDB ALTER TABLE waits for a metadata lock, which
 * innodb_lock_wait_timeout (row locks) does not cover and lock_wait_timeout
 * does, so the write session carries QUERYPROXY_LOCK_TIMEOUT in both.
 * PostgreSQL's lock_timeout already covers table locks and is checked alongside.
 *
 * The request runs in a child process with a hard limit, so a wait that is not
 * bounded fails the test instead of hanging the job.
 *
 * Group "integration"; skipped without QUERYPROXY_IT_* (see IntegrationTarget).
 */

use App\Enums\DbDriver;
use App\Enums\QueryRequestStatus;
use Tests\Integration\IntegrationTarget;

beforeEach(function () {
    if (! IntegrationTarget::configured()) {
        IntegrationTarget::failIfRequired('the server is not configured.');
        $this->markTestSkipped(IntegrationTarget::SKIP_MESSAGE);
    }

    // SQL Server releases a reader's locks at once, and the PostgreSQL-compatible
    // systems change schemas without this kind of wait.
    if (IntegrationTarget::driver() === DbDriver::Sqlsrv || IntegrationTarget::flavor() !== '') {
        $this->markTestSkipped('A table held by a reading transaction does not make DDL wait this way on this server.');
    }

    $this->it = IntegrationTarget::start();
});

afterEach(function () {
    if (isset($this->it)) {
        $this->it->stop();
    }
});

test('an ALTER TABLE request gives up on a table another session is using', function () {
    $lockTimeout = 2;
    $request = $this->it->request($this->it->connection(), 'ALTER TABLE {items} ADD extra INT', 'write', ['is_ddl' => true]);

    // Reading inside an open transaction keeps the table's metadata lock until it ends.
    $holder = $this->it->session('holder');
    $holder->beginTransaction();
    $executor = null;

    try {
        $holder->select('SELECT id FROM '.$this->it->table('items'));

        $executor = $this->it->startExecutor($request, ['QUERYPROXY_LOCK_TIMEOUT' => (string) $lockTimeout], timeout: 60);

        expect(IntegrationTarget::waitForExit($executor, 30))->toBeTrue('the ALTER TABLE was still waiting for the lock after 30 seconds');
        expect($executor->getExitCode())->toBe(0, $executor->getOutput().$executor->getErrorOutput());

        $request->refresh();

        expect($request->status)->toBe(QueryRequestStatus::Failed)
            ->and($request->error_message)->toMatch(IntegrationTarget::driver() === DbDriver::Pgsql ? '/lock timeout/i' : '/lock wait timeout exceeded/i')
            ->and($request->duration_ms)->toBeLessThanOrEqual(($lockTimeout + 2) * 1000);
    } finally {
        $executor?->stop(0);
        $holder->rollBack();
    }

    $columns = $this->it->admin()->selectOne(
        "SELECT COUNT(*) AS n FROM information_schema.columns WHERE table_name = ? AND column_name = 'extra'",
        [$this->it->table('items')],
    );

    expect((int) $columns->n)->toBe(0);
});

test('only the write session limits the metadata lock wait', function () {
    if (! IntegrationTarget::isMysqlFamily()) {
        $this->markTestSkipped('lock_wait_timeout is a MySQL / MariaDB setting.');
    }

    config(['queryproxy.lock_timeout' => 7]);
    $connection = $this->it->connection();

    $write = $this->it->execute($this->it->request($connection, 'INSERT INTO {sink} SELECT @@SESSION.lock_wait_timeout', 'write'));
    $read = $this->it->execute($this->it->request($connection, 'SELECT @@SESSION.lock_wait_timeout'));

    expect($write->status)->toBe(QueryRequestStatus::Completed, (string) $write->error_message)
        ->and((int) $this->it->admin()->selectOne('SELECT n FROM '.$this->it->table('sink'))->n)->toBe(7)
        ->and($read->status)->toBe(QueryRequestStatus::Completed, (string) $read->error_message)
        ->and($this->it->resultRows($read))->toBe([[(string) $this->it->admin()->scalar('SELECT @@GLOBAL.lock_wait_timeout')]]);
});
