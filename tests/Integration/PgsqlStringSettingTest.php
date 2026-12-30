<?php

/*
 * standard_conforming_strings on the sessions user SQL runs on. The SQL guard
 * reads a backslash in a '...' string as a plain character; a server, database
 * or role that has the setting off would read it as an escape. So a session
 * that comes up with it off is replaced by a login that asks for "on" at
 * start-up (RESET ALL and DISCARD ALL then give back "on" too), and no session
 * on which a reset would leave it off is used. Where the setting is on, the
 * login is the configured one and nothing else.
 *
 * Every test logs in as a role of its own whose setting is off; the server's
 * configuration is never changed and the role is dropped again. A connection
 * pooler is played by a factory that sends no start-up setting (it gets lost on
 * the way) and by a small relay that lists the logins it sees and refuses the
 * ones with a start-up parameter.
 *
 * Group "integration"; skipped without QUERYPROXY_IT_* or on another driver.
 */

use App\Enums\DbDriver;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\QueryRequestStatus;
use App\Models\Connection;
use App\Services\Connections\DynamicConnectionFactory;
use App\Services\Execution\TargetSession;
use Illuminate\Database\Connection as DatabaseConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Process\Process;
use Tests\Integration\IntegrationTarget;
use Tests\Integration\Migrations\MigrationItWorld;

/** The password of the role each test creates. */
const IT_STRINGS_PASSWORD = 'Qp!Strings_4k';

/** 1 when the session that runs it reads plain strings the standard way. */
const IT_STRINGS_PROBE = "SELECT CASE current_setting('standard_conforming_strings') WHEN 'on' THEN 1 ELSE 0 END";

/*
 * A pooler that takes no "options" start-up parameter: it refuses a login that
 * carries one, in the words it is given, and relays every other login to the
 * server, one at a time. Each connection is listed on its output: "plain" or
 * "options" for a login, "none" for one that left before logging in.
 */
const IT_STRINGS_RELAY = <<<'PHP'
    $read = function ($stream, int $length): ?string {
        for ($data = ''; strlen($data) < $length; $data .= $chunk) {
            $chunk = fread($stream, $length - strlen($data));
            if ($chunk === false || $chunk === '') {
                return null;
            }
        }
        return $data;
    };
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    echo substr(strrchr(stream_socket_get_name($listener, false), ':'), 1), "\n";
    while ($client = stream_socket_accept($listener, 120)) {
        // Answer "no" to the TLS and GSS encryption requests until the start-up packet comes.
        do {
            $head = $read($client, 8);
            if ($head === null) {
                echo "none\n";
                fclose($client);
                continue 2;
            }
            ['length' => $length, 'code' => $code] = unpack('Nlength/Ncode', $head);
            $encryption = in_array($code, [80877103, 80877104], true);
            if ($encryption) {
                fwrite($client, 'N');
            }
        } while ($encryption);
        $startup = $head.$read($client, $length - 8);
        $asksForOptions = str_contains($startup, "\0options\0");
        echo $asksForOptions ? "options\n" : "plain\n";
        if ($asksForOptions) {
            $body = "SFATAL\0C08P01\0M".$argv[3]."\0\0";
            fwrite($client, 'E'.pack('N', strlen($body) + 4).$body);
            fclose($client);
            continue;
        }
        $server = stream_socket_client('tcp://'.$argv[1].':'.$argv[2]);
        fwrite($server, $startup);
        while (true) {
            $ready = [$client, $server];
            $write = $except = null;
            if (! stream_select($ready, $write, $except, 120)) {
                break;
            }
            foreach ($ready as $from) {
                $chunk = fread($from, 65536);
                if ($chunk === false || $chunk === '') {
                    break 2;
                }
                fwrite($from === $client ? $server : $client, $chunk);
            }
        }
        fclose($client);
        fclose($server);
    }
    PHP;

beforeEach(function () {
    if (! IntegrationTarget::configured()) {
        IntegrationTarget::failIfRequired('the server is not configured.');
        $this->markTestSkipped(IntegrationTarget::SKIP_MESSAGE);
    }

    // CockroachDB has no "off" to protect against.
    if (IntegrationTarget::driver() !== DbDriver::Pgsql || IntegrationTarget::isCockroach()) {
        $this->markTestSkipped('PostgreSQL and YugabyteDB only.');
    }

    Notification::fake();

    $this->it = IntegrationTarget::start();
    $this->world = MigrationItWorld::make($this->it);

    $admin = $this->it->admin();
    $this->role = $this->it->suffix.'_scs';

    $admin->statement("CREATE ROLE {$this->role} LOGIN PASSWORD '".IT_STRINGS_PASSWORD."'");
    $admin->statement("ALTER ROLE {$this->role} SET standard_conforming_strings = off");
    $admin->statement("GRANT USAGE, CREATE ON SCHEMA public TO {$this->role}");
    $admin->statement('GRANT SELECT, INSERT ON '.$this->it->table('sink')." TO {$this->role}");

    $this->connection = $this->world->connection;
    $this->connection->update([
        'username' => $this->role,
        'password' => IT_STRINGS_PASSWORD,
        'read_username' => $this->role,
        'read_password' => IT_STRINGS_PASSWORD,
    ]);
});

afterEach(function () {
    if (isset($this->relay)) {
        $this->relay->stop(0);
    }

    if (! isset($this->it)) {
        return;
    }

    try {
        if (isset($this->connection)) {
            app(DynamicConnectionFactory::class)->purge($this->connection);
        }

        if (isset($this->role)) {
            DB::purge('it_plain');
            $this->it->admin()->statement("DROP OWNED BY {$this->role}");
            $this->it->admin()->statement("DROP ROLE IF EXISTS {$this->role}");
        }
    } finally {
        $this->it->stop();
    }
});

function itStringsSetting(DatabaseConnection $db): string
{
    return (string) $db->scalar('SHOW standard_conforming_strings');
}

/** Stand in for a pooler that drops the start-up setting on the way to the server. */
function itDropStartupSettings(): void
{
    app()->instance(DynamicConnectionFactory::class, new class(app(TargetSession::class)) extends DynamicConnectionFactory
    {
        protected function pgsqlStartupSettings(): array
        {
            return [];
        }
    });
}

/** The stored connection pointed at the relay, which refuses a start-up parameter with $refusal. */
function itThroughPooler(object $test, Connection $connection, string $refusal = 'unsupported startup parameter: options'): Connection
{
    $test->relay = new Process([PHP_BINARY, '-r', IT_STRINGS_RELAY, IntegrationTarget::env('HOST'), IntegrationTarget::env('PORT'), $refusal]);
    $test->relay->setTimeout(null);
    $test->relay->start();
    $test->relay->waitUntil(fn (): bool => str_contains($test->relay->getOutput(), "\n"));

    $connection->update(['host' => '127.0.0.1', 'port' => (int) trim($test->relay->getOutput())]);

    return $connection;
}

/**
 * The connections the relay has seen, in order (its first line is its port).
 *
 * @return list<string>
 */
function itPoolerLogins(object $test): array
{
    return array_slice(explode("\n", trim($test->relay->getOutput())), 1);
}

test('the role of these tests reads plain strings the other way without QueryProxy', function () {
    config(['database.connections.it_plain' => ['username' => $this->role, 'password' => IT_STRINGS_PASSWORD] + IntegrationTarget::adminConfig()]);

    expect(itStringsSetting(DB::connection('it_plain')))->toBe('off');
});

test('a session has the setting on, also after RESET ALL, DISCARD ALL and a reconnect', function (string $configure) {
    $db = DB::connection(app(DynamicConnectionFactory::class)->{$configure}($this->connection));

    expect(itStringsSetting($db))->toBe('on');

    foreach (['RESET ALL', 'DISCARD ALL', 'RESET standard_conforming_strings', 'SET standard_conforming_strings TO DEFAULT'] as $reset) {
        $db->unprepared($reset);

        expect(itStringsSetting($db))->toBe('on', $reset);
    }

    $db->reconnect();

    expect(itStringsSetting($db))->toBe('on');
})->with([
    'the main identity (write and migration runs)' => ['configure'],
    'the read identity' => ['configureRead'],
]);

test('a read request runs with the setting on', function () {
    $request = $this->it->execute($this->it->request($this->connection, 'SHOW standard_conforming_strings'));

    expect($request->status)->toBe(QueryRequestStatus::Completed, (string) $request->error_message)
        ->and($this->it->resultRows($request))->toBe([['on']]);
});

test('a write request keeps the setting on after RESET ALL', function () {
    $sql = 'INSERT INTO {sink} (n) '.IT_STRINGS_PROBE.'; RESET ALL; INSERT INTO {sink} (n) '.IT_STRINGS_PROBE;

    $request = $this->it->execute($this->it->request($this->connection, $sql, 'write', ['statement_count' => 3]));

    expect($request->status)->toBe(QueryRequestStatus::Completed, (string) $request->error_message)
        ->and($this->it->admin()->table($this->it->table('sink'))->pluck('n')->map(intval(...))->all())->toBe([1, 1]);
});

test('a migration keeps the setting on after RESET ALL', function () {
    if (IntegrationTarget::isYugabyte()) {
        $this->markTestSkipped('Migrations are not supported on YugabyteDB.');
    }

    $w = $this->world;
    $w->publish('CREATE TABLE {m1} AS '.IT_STRINGS_PROBE.' AS v; RESET ALL; CREATE TABLE {m2} AS '.IT_STRINGS_PROBE.' AS v');

    $run = $w->apply();

    expect($run->status)->toBe(MigrationRunStatus::Succeeded, (string) $w->step($run, 1)->error_message);

    foreach (['m1', 'm2'] as $table) {
        expect((int) $this->it->admin()->table($this->it->table($table))->value('v'))->toBe(1, $table);
    }
});

test('when a pooler drops the setting and the role has it off, no user SQL runs', function () {
    itDropStartupSettings();

    $request = $this->it->execute($this->it->request($this->connection, 'INSERT INTO {sink} (n) VALUES (1)', 'write'));

    expect($request->status)->toBe(QueryRequestStatus::Failed)
        ->and($request->error_message)->toContain('standard_conforming_strings is off')
        ->and($request->error_message)->toContain('connection pooler')
        ->and($this->it->sinkCount())->toBe(0);

    $read = $this->it->execute($this->it->request($this->connection, 'SELECT n FROM {sink}'));

    expect($read->status)->toBe(QueryRequestStatus::Failed)
        ->and($read->error_message)->toContain('standard_conforming_strings is off');
});

test('when a pooler drops the setting and the role has it off, no migration statement runs', function () {
    if (IntegrationTarget::isYugabyte()) {
        $this->markTestSkipped('Migrations are not supported on YugabyteDB.');
    }

    itDropStartupSettings();

    $w = $this->world;
    $w->publish('INSERT INTO {sink} (n) VALUES (1)');

    $run = $w->apply();
    $step = $w->step($run, 1);

    expect($run->status)->toBe(MigrationRunStatus::Failed)
        ->and($step->status)->toBe(MigrationStepStatus::NotApplied)
        ->and($step->error_message)->toContain('standard_conforming_strings is off')
        ->and($this->it->sinkCount())->toBe(0);
});

test('a pooler that drops the setting changes nothing where the default is on', function () {
    itDropStartupSettings();

    $this->it->admin()->statement("ALTER ROLE {$this->role} RESET standard_conforming_strings");

    $db = DB::connection(app(DynamicConnectionFactory::class)->configure($this->connection));

    expect(itStringsSetting($db))->toBe('on');
});

dataset('pooler refusals', [
    'PgBouncer' => ['unsupported startup parameter: options'],
    'AWS RDS Proxy' => ["Feature not supported: RDS Proxy currently doesn't support command-line options"],
    'words nobody has seen' => ['the gateway does not take that'],
]);

test('where the default is on there is one login, without a start-up parameter', function (string $refusal) {
    $this->it->admin()->statement("ALTER ROLE {$this->role} RESET standard_conforming_strings");

    $db = DB::connection(app(DynamicConnectionFactory::class)->configure(itThroughPooler($this, $this->connection, $refusal)));

    expect(itStringsSetting($db))->toBe('on')
        ->and(itPoolerLogins($this))->toBe(['plain']);
})->with('pooler refusals');

test('a pooler that refuses the start-up parameter gets no user SQL onto a session that has it off', function (string $refusal) {
    $connection = itThroughPooler($this, $this->connection, $refusal);

    $request = $this->it->execute($this->it->request($connection, 'INSERT INTO {sink} (n) VALUES (1)', 'write'));

    expect($request->status)->toBe(QueryRequestStatus::Failed)
        ->and($request->error_message)->toContain('standard_conforming_strings is off')
        // What the pooler said is not lost.
        ->and($request->error_message)->toContain($refusal)
        ->and($this->it->sinkCount())->toBe(0)
        ->and(itPoolerLogins($this))->toBe(['plain', 'options']);
})->with('pooler refusals');

test('a wrong password is reported as it is, after one login', function () {
    $this->connection->update(['password' => 'Qp!Wrong_1z', 'read_password' => 'Qp!Wrong_1z']);

    $result = app(DynamicConnectionFactory::class)->test(itThroughPooler($this, $this->connection));

    expect($result['ok'])->toBeFalse()
        ->and($result['error'])->toContain('password authentication failed')
        ->and($result['error'])->not->toContain('standard_conforming_strings')
        ->and(itPoolerLogins($this))->toBe(['plain']);
});

test('a TLS requirement that cannot be met is reported as it is, without a second attempt', function () {
    // The relay answers the TLS request with "no".
    $this->connection->update(['options' => ['tls' => ['mode' => 'require']]]);

    $result = app(DynamicConnectionFactory::class)->test(itThroughPooler($this, $this->connection));

    expect($result['ok'])->toBeFalse()
        ->and($result['error'])->toContain('SSL')
        ->and($result['error'])->not->toContain('standard_conforming_strings');

    $this->relay->waitUntil(fn (): bool => itPoolerLogins($this) !== []);

    expect(itPoolerLogins($this))->toBe(['none']);
});
