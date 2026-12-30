<?php

/*
 * MigrationExecutor sends a PostgreSQL statement without a server-side prepare
 * only when the server cannot read it as more than one. That takes two checks:
 * the text holds one statement when read as UTF-8, and the server says it does
 * read UTF-8 with standard strings. Every text PostgreSQL may read as two, and
 * every other session, must answer false.
 */

use App\Services\Migrations\MigrationExecutor;
use Illuminate\Database\Connection as DatabaseConnection;

function executorCheck(string $method, mixed $argument): bool
{
    $executor = (new ReflectionClass(MigrationExecutor::class))->newInstanceWithoutConstructor();

    return (new ReflectionMethod(MigrationExecutor::class, $method))->invoke($executor, $argument);
}

function isSinglePgsqlStatement(string $sql): bool
{
    return executorCheck('isSinglePgsqlStatement', $sql);
}

test('text PostgreSQL reads as one statement', function (string $sql) {
    expect(isSinglePgsqlStatement($sql))->toBeTrue();
})->with([
    'no semicolon' => [<<<'SQL'
        UPDATE t SET a = 1 WHERE data ? 'k'
        SQL],
    'in a string' => [<<<'SQL'
        SELECT 'a;b', 'it''s; fine'
        SQL],
    'in a quoted identifier' => [<<<'SQL'
        SELECT 1 AS "a;b'c"
        SQL],
    'in a line comment' => ["-- why?; because\nSELECT 1"],
    'in nested comments' => ['SELECT 1 /* a; /* b; */ c; */'],
    'in a dollar-quoted body' => [<<<'SQL'
        CREATE FUNCTION f() RETURNS int LANGUAGE sql AS $body$ SELECT 1; $$;' $body$
        SQL],
    'in an E string with escapes' => [<<<'SQL'
        UPDATE t SET note = E'a;\nb' WHERE data ? 'k'
        SQL],
    'after an escaped quote in an E string' => [<<<'SQL'
        SELECT e'a\';''\\', ';'
        SQL],
    'a backslash in a comment' => [<<<'SQL'
        SELECT 1 /* C:\tmp; */
        SQL],
    'a backslash in a dollar-quoted body' => [<<<'SQL'
        DO $$ BEGIN PERFORM E'\n'; END $$
        SQL],
    // As UTF-8 the "\" escapes the quote; other encodings are the session check's to refuse.
    'a backslash after a non-ASCII byte' => [<<<'SQL'
        UPDATE t SET note = E'sonuç\n;' WHERE data ? 'k'
        SQL],
]);

test('text PostgreSQL reads as two statements, or may', function (string $sql) {
    expect(isSinglePgsqlStatement($sql))->toBeFalse();
})->with([
    'two statements' => ['SELECT 1; SELECT 2'],
    'a quote inside a dollar quote' => [<<<'SQL'
        INSERT INTO t VALUES ($a$'$a$); GRANT SELECT ON t TO PUBLIC; -- '
        SQL],
    'a "$" inside a name' => [<<<'SQL'
        SELECT 1 AS a$b$, $x$'$x$; GRANT SELECT ON t TO PUBLIC; -- $b$ '
        SQL],
    'two names holding "$"' => [<<<'SQL'
        SELECT 1 AS a$b$; DROP TABLE t; SELECT 2 AS c$b$
        SQL],
    'a dollar quote after a number' => [<<<'SQL'
        SELECT 1$a$ ' $a$; DROP TABLE t; -- '
        SQL],
    'a quote inside nested comments' => [<<<'SQL'
        SELECT 1 /* /* */ ' */ ; GRANT SELECT ON t TO PUBLIC; -- '
        SQL],
    'a line comment ended by a carriage return' => ["SELECT 1 -- x\r; SELECT 2"],
    // With standard_conforming_strings on, the first string ends at the "\".
    'a backslash in a plain string' => [<<<'SQL'
        SELECT 'a\'; DROP TABLE t; SELECT ' b'
        SQL],
    // With it off, the first string ends after ", " and the ";" is a separator.
    'a backslash read with standard_conforming_strings off' => [<<<'SQL'
        SELECT 'a\', '; DROP TABLE t; -- '
        SQL],
    'a continued E string' => ["SELECT E'a'\n'b\\'; still one string'"],
    'a name ending in "e" before a string' => [<<<'SQL'
        SELECT date'a\'; DROP TABLE t; SELECT ' b'
        SQL],
    'an unterminated string' => ["SELECT 'a; b"],
    'an unterminated E string' => [<<<'SQL'
        SELECT E'a;\'
        SQL],
    'an unterminated quoted identifier' => ['SELECT "a; b'],
    'an unterminated comment' => ['SELECT 1 /* /* */ ; SELECT 2'],
    'an unterminated dollar quote' => ['SELECT $x$ a; b'],
]);

// SHOW is the only question asked: a function, operator or cast in it could be replaced on the target.
test('only a session that reads UTF-8 with standard strings is trusted', function (array $settings, bool $trusted) {
    [$client, $server, $standard] = $settings;
    $answers = [
        'SHOW client_encoding' => $client,
        'SHOW server_encoding' => $server,
        'SHOW standard_conforming_strings' => $standard,
    ];
    $db = Mockery::mock(DatabaseConnection::class);
    $db->shouldReceive('scalar')->atLeast()->once()->andReturnUsing(fn (string $query) => $answers[$query]);

    expect(executorCheck('sessionReadsUtf8Text', $db))->toBe($trusted);
})->with([
    'UTF-8, standard strings' => [['UTF8', 'UTF8', 'on'], true],
    'SHIFT_JIS_2004 client' => [['SHIFT_JIS_2004', 'UTF8', 'on'], false],
    'SJIS client' => [['SJIS', 'UTF8', 'on'], false],
    'SQL_ASCII client' => [['SQL_ASCII', 'UTF8', 'on'], false],
    'another server encoding' => [['UTF8', 'LATIN1', 'on'], false],
    'non-standard strings' => [['UTF8', 'UTF8', 'off'], false],
    'another spelling' => [['utf8', 'UTF8', 'on'], false],
    'no client_encoding row' => [[null, 'UTF8', 'on'], false],
    'no server_encoding row' => [['UTF8', null, 'on'], false],
    'no standard_conforming_strings row' => [['UTF8', 'UTF8', null], false],
]);

test('a session that cannot be read is not answered for', function () {
    $db = Mockery::mock(DatabaseConnection::class);
    $db->shouldReceive('scalar')->once()->andThrow(new RuntimeException('server closed the connection'));

    expect(fn () => executorCheck('sessionReadsUtf8Text', $db))->toThrow(RuntimeException::class);
});

test('a text the pattern cannot get through is not taken for one statement', function () {
    $limits = ['pcre.jit' => ini_get('pcre.jit'), 'pcre.backtrack_limit' => ini_get('pcre.backtrack_limit')];
    ini_set('pcre.jit', '0');
    ini_set('pcre.backtrack_limit', '1000');

    try {
        // One statement, but the dollar-quoted body is longer than the limit allows to scan.
        expect(isSinglePgsqlStatement('SELECT $$'.str_repeat('a;', 10_000).'$$'))->toBeFalse()
            ->and(preg_last_error())->toBe(PREG_BACKTRACK_LIMIT_ERROR);
    } finally {
        foreach ($limits as $option => $value) {
            ini_set($option, $value);
        }
    }
});
