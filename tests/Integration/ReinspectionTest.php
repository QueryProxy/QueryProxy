<?php

/*
 * The second look the executor takes at an approved request (Faz 23), on a
 * real server: what the current guard refuses is not sent, and what was
 * submitted through the service still runs, with the LIMIT the guard added
 * and with line comments in front of a statement separator.
 *
 * Group "integration"; skipped without QUERYPROXY_IT_* (see IntegrationTarget).
 */

use App\Enums\DbDriver;
use App\Enums\QueryRequestStatus;
use App\Models\Connection;
use App\Models\QueryRequest;
use App\Services\Connections\DynamicConnectionFactory;
use App\Services\Requests\RequestSubmissionService;
use Tests\Integration\IntegrationTarget;

beforeEach(function () {
    if (! IntegrationTarget::configured()) {
        IntegrationTarget::failIfRequired('the server is not configured.');
        $this->markTestSkipped(IntegrationTarget::SKIP_MESSAGE);
    }

    $this->it = IntegrationTarget::start();
});

afterEach(function () {
    if (isset($this->it)) {
        $this->it->stop();
    }
});

/** Submit through the service, so the stored fields are the real ones, and queue the request. */
function itSubmitted(IntegrationTarget $it, Connection $connection, string $sql): QueryRequest
{
    $connection->grantedUsers()->syncWithoutDetaching([$it->owner->id]);

    $request = app(RequestSubmissionService::class)->submit($it->owner, $connection, $it->sql($sql), null);
    $request->update(['status' => QueryRequestStatus::Queued]);

    return $request;
}

test('a transaction with a line comment before each ";" runs as approved', function (string $comment) {
    if ($comment === '#' && ! in_array(IntegrationTarget::driver(), [DbDriver::Mysql, DbDriver::Mariadb], true)) {
        $this->markTestSkipped('"#" starts a comment on MySQL and MariaDB only.');
    }

    $request = itSubmitted($this->it, $this->it->connection(),
        "BEGIN; UPDATE {items} SET label = 'first' WHERE id = 1 {$comment} one\n; ".
        "UPDATE {items} SET label = 'second' WHERE id = 2 {$comment} two\n; COMMIT;");

    $request = $this->it->execute($request);

    expect($request->status)->toBe(QueryRequestStatus::Completed, (string) $request->error_message)
        ->and($request->statement_count)->toBe(2)
        ->and($request->affected_rows)->toBe(2)
        ->and($this->it->itemLabel(1))->toBe('first')
        ->and($this->it->itemLabel(2))->toBe('second');
})->with(['--', '#']);

// The stored form of an earlier release: the ";" sits inside the comment, so
// the two statements reach the server as one, which it cannot parse.
test('a request stored with the ";" inside a line comment changes nothing', function () {
    if (IntegrationTarget::driver() === DbDriver::Sqlsrv) {
        $this->markTestSkipped('T-SQL needs no ";" between statements: both run there, as before.');
    }

    $request = $this->it->execute($this->it->request($this->it->connection(),
        "UPDATE {items} SET label = 'first' WHERE id = 1 -- one;\nUPDATE {items} SET label = 'second' WHERE id = 2",
        'write', ['is_transaction' => true, 'statement_count' => 2]));

    expect($request->status)->toBe(QueryRequestStatus::Failed)
        ->and($this->it->itemLabel(1))->toBe('one')
        ->and($this->it->itemLabel(2))->toBe('two');
});

test('an approved read the current guard refuses is not run', function () {
    $request = $this->it->request($this->it->connection(), "SELECT id FROM {items}\0 WHERE id = 1");

    // Nothing may reach the server: the connection is not even configured.
    $this->partialMock(DynamicConnectionFactory::class, fn ($mock) => $mock->shouldNotReceive('configure', 'configureRead'));

    $request = $this->it->execute($request);

    expect($request->status)->toBe(QueryRequestStatus::Failed)
        ->and($request->error_message)->toContain('current SQL guard refuses')
        ->and($request->result_path)->toBeNull();
});

test('a read with the LIMIT the guard added still runs', function (string $sql) {
    $request = itSubmitted($this->it, $this->it->connection(), $sql);

    expect($request->sql_prepared)->toContain(IntegrationTarget::driver() === DbDriver::Sqlsrv ? 'TOP' : 'LIMIT 1000');

    $request = $this->it->execute($request);

    expect($request->status)->toBe(QueryRequestStatus::Completed, (string) $request->error_message)
        ->and($request->result_row_count)->toBe(5);
})->with([
    'a plain select' => ['SELECT id, label FROM {items} ORDER BY id'],
    'ending in a line comment' => ['SELECT id, label FROM {items} ORDER BY id -- all of them'],
    'inside a transaction' => ['BEGIN; SELECT id, label FROM {items} ORDER BY id; COMMIT;'],
]);
