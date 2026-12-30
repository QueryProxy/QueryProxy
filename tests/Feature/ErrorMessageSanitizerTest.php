<?php

use App\Models\Connection;
use App\Models\MaskingRule;
use App\Services\Masking\ErrorMessageSanitizer;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;

/*
 * The wording is that of PostgreSQL, MySQL, MariaDB, SQL Server and SQLite:
 * what each one repeats from a statement, and what of its message has to stay.
 */

/** @param  Collection<int, MaskingRule>|null  $rules  none when null */
function sanitizedMessage(Throwable|string $error, ?Collection $rules = null): string
{
    $connection = new Connection(['host' => 'db.internal', 'database' => 'ledger_db', 'username' => 'ledger_login', 'password' => 'ledger_password']);

    return app(ErrorMessageSanitizer::class)->sanitize($error, $connection, $rules ?? collect());
}

/** A column rule of the default set and one a team wrote itself. */
function secretColumnRules(): Collection
{
    return collect(['*password*|*secret*|*token*', 'salary'])->map(fn (string $pattern) => new MaskingRule([
        'match_type' => 'column', 'pattern' => $pattern, 'strategy' => 'full', 'enabled' => true,
    ]));
}

dataset('messages that repeat the statement', [
    "Laravel's suffix with the bindings" => [
        "SQLSTATE[HY000]: General error: 1 no such table: t (Connection: c, Host: h, Port: 5432, Database: d, SQL: select * from t where a = 'orchid')",
        'SQLSTATE[HY000]: General error: 1 no such table: t',
    ],
    'PostgreSQL: line and caret' => [
        "SQLSTATE[42703]: Undefined column: 7 ERROR:  column \"nope\" does not exist\nLINE 1: SELECT nope FROM t WHERE a = 'orchid'\n               ^\nHINT:  Perhaps you meant \"name\".",
        "SQLSTATE[42703]: Undefined column: 7 ERROR:  column \"nope\" does not exist\nHINT:  Perhaps you meant \"name\".",
    ],
    'PostgreSQL: context of a DO block' => [
        "SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"t_pkey\"\nCONTEXT:  SQL statement \"INSERT INTO t\nVALUES (100, 'orchid')\"\nPL/pgSQL function inline_code_block line 1 at SQL statement",
        "SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"t_pkey\"\nCONTEXT:  PL/pgSQL function inline_code_block line 1 at SQL statement",
    ],
    'PostgreSQL: inner query' => [
        "SQLSTATE[42601]: Syntax error: 7 ERROR:  syntax error at or near \"SELEC\"\nLINE 1: SELEC 'orchid'\n        ^\nQUERY:  SELEC 'orchid'\nCONTEXT:  PL/pgSQL function inline_code_block line 1 at EXECUTE",
        "SQLSTATE[42601]: Syntax error: 7 ERROR:  syntax error at or near \"SELEC\"\nCONTEXT:  PL/pgSQL function inline_code_block line 1 at EXECUTE",
    ],
    'PostgreSQL: where a lock was waited for' => [
        "SQLSTATE[55P03]: Lock not available: 7 ERROR:  canceling statement due to lock timeout\nCONTEXT:  while updating tuple (0,1) in relation \"accounts\"",
        "SQLSTATE[55P03]: Lock not available: 7 ERROR:  canceling statement due to lock timeout\nCONTEXT:  while updating tuple (0,1) in relation \"accounts\"",
    ],
    'PostgreSQL: a function and its caller' => [
        "ERROR:  division by zero\nCONTEXT:  SQL statement \"SELECT 'orchid'\"\nPL/pgSQL function public.\"Close Books\"(integer,character varying) line 3 at PERFORM\nSQL statement \"SELECT f('orchid')\"\nPL/pgSQL function inline_code_block line 1 at PERFORM",
        "ERROR:  division by zero\nCONTEXT:  PL/pgSQL function public.\"Close Books\"(integer,character varying) line 3 at PERFORM\nPL/pgSQL function inline_code_block line 1 at PERFORM",
    ],
    'PostgreSQL: data and lines of an unknown kind' => [
        "ERROR:  invalid input syntax for type json\nDETAIL:  Token is invalid.\nCONTEXT:  JSON data, line 1: {\"a\": orchid...\nCOPY t, line 1: \"orchid\"\nsomething orchid",
        "ERROR:  invalid input syntax for type json\nDETAIL:  Token is invalid.",
    ],
    'PostgreSQL: a literal as the token' => [
        "SQLSTATE[42601]: Syntax error: 7 ERROR:  syntax error at or near \"'orchid'\"",
        'SQLSTATE[42601]: Syntax error: 7 ERROR:  syntax error at or near ?',
    ],
    'PostgreSQL: a literal over two lines as the token' => [
        "ERROR:  unterminated quoted string at or near \"'first\norchid\"",
        'ERROR:  unterminated quoted string at or near ?',
    ],
    'PostgreSQL: a token does not take the hint with it' => [
        "ERROR:  syntax error at or near \"$1\"\nHINT:  use \"b\" instead.",
        "ERROR:  syntax error at or near ?\nHINT:  use \"b\" instead.",
    ],
    'PostgreSQL: punctuation as the token' => [
        'ERROR:  syntax error at or near ")"',
        'ERROR:  syntax error at or near ")"',
    ],
    'PostgreSQL: a redacted name as the token' => [
        "ERROR:  syntax error at or near \"ledger_db_archive\"\nHINT:  Perhaps \"x\".",
        "ERROR:  syntax error at or near \"[redacted]_archive\"\nHINT:  Perhaps \"x\".",
    ],
    'MySQL: fragment' => [
        "You have an error in your SQL syntax; check the manual that corresponds to your MySQL server version for the right syntax to use near 'FRM t WHERE a = 'orchid'' at line 1",
        'You have an error in your SQL syntax; check the manual that corresponds to your MySQL server version for the right syntax to use near ? at line 1',
    ],
    'MariaDB: fragment that is a literal' => [
        "You have an error in your SQL syntax near ''orchid'' at line 1",
        'You have an error in your SQL syntax near ? at line 1',
    ],
    'MariaDB: a literal of symbols' => [
        "You have an error in your SQL syntax near ''!@#%'' at line 1",
        'You have an error in your SQL syntax near ? at line 1',
    ],
    'MySQL: punctuation as the fragment' => [
        "You have an error in your SQL syntax near '(' at line 1",
        "You have an error in your SQL syntax near '(' at line 1",
    ],
    'MySQL: end of the statement' => [
        "You have an error in your SQL syntax near '' at line 1",
        "You have an error in your SQL syntax near '' at line 1",
    ],
    'SQL Server: fragment' => [
        "[SQL Server]Incorrect syntax near 'orchid'.",
        '[SQL Server]Incorrect syntax near ?.',
    ],
    'SQL Server: punctuation as the fragment' => [
        "[SQL Server]Incorrect syntax near ')'.",
        "[SQL Server]Incorrect syntax near ')'.",
    ],
    'SQL Server: open string' => [
        "[SQL Server]Unclosed quotation mark after the character string 'orchid'.",
        '[SQL Server]Unclosed quotation mark after the character string ?.',
    ],
    'SQLite: a token it cannot read' => [
        "SQLSTATE[HY000]: General error: 1 unrecognized token: \"x'orchid'\"",
        'SQLSTATE[HY000]: General error: 1 unrecognized token: ?',
    ],
    // ADR-014: these are left to the connection's masking rules.
    'a value the database names itself' => [
        "Duplicate entry 'orchid' for key 'users.code'",
        "Duplicate entry 'orchid' for key 'users.code'",
    ],
]);

test('the statement is cut from a message and what the database says itself stays', function (string $message, string $expected) {
    expect(sanitizedMessage($message))->toBe($expected);
})->with('messages that repeat the statement');

test('a second pass leaves the message as the first one stored it', function (string $message) {
    foreach ([null, secretColumnRules()] as $rules) {
        $stored = sanitizedMessage($message, $rules);

        expect(sanitizedMessage($stored, $rules))->toBe($stored)
            ->and(sanitizedMessage($stored.' Check the target before submitting it again.', $rules))->toBe($stored.' Check the target before submitting it again.');
    }
})->with('messages that repeat the statement');

test('a column rule applies when only the statement names the column', function (string $column, string $driverMessage, string $expected) {
    $error = new QueryException('target', "update people set {$column} = ?", ['AB-7731'], new PDOException($driverMessage));

    // From the exception, as a run stores it, and from the full text, as a message stored before reads.
    expect(sanitizedMessage($error, secretColumnRules()))->toBe($expected)
        ->and(sanitizedMessage($error->getMessage(), secretColumnRules()))->toBe($expected);
})->with(['account_token', 'salary'])->with([
    'PostgreSQL: invalid value' => [
        'SQLSTATE[22P02]: invalid input syntax for type integer: "AB-7731"',
        'SQLSTATE[22P02]: invalid input syntax for type integer: "*****"',
    ],
    'MySQL: duplicate entry' => [
        "SQLSTATE[23000]: 1062 Duplicate entry 'AB-7731' for key 'people.uq_1'",
        "SQLSTATE[23000]: 1062 Duplicate entry '*****' for key 'people.uq_1'",
    ],
    'MySQL: truncated value' => [
        "SQLSTATE[22007]: 1292 Truncated incorrect DOUBLE value: 'AB-7731'",
        "SQLSTATE[22007]: 1292 Truncated incorrect DOUBLE value: '*****'",
    ],
]);

test('a stray quote in the statement still masks the whole message under a column rule', function () {
    $error = new QueryException('target', "update people set salary = 1 -- don't", [], new PDOException('SQLSTATE[HY000]: out of range value 7731'));

    expect(sanitizedMessage($error, secretColumnRules()))->toBe('*****');
});

test('a query exception gives the message of the driver alone, whatever the statement holds', function () {
    $error = new QueryException('target', "select '(Connection: x, SQL: ' , ?", ['orchid'], new PDOException('SQLSTATE[22012]: Division by zero'));

    expect(sanitizedMessage($error))->toBe('SQLSTATE[22012]: Division by zero');
});

// Without the statement behind it, the message ends at the second key: the first must not run into it.
test('both values of a key conflict are masked by a rule that matches a whole value', function () {
    $rules = collect([new MaskingRule(['match_type' => 'regex', 'pattern' => '/\A[A-Z]{2}-\d{4}\z/', 'strategy' => 'full', 'enabled' => true])]);
    $error = new QueryException('target', 'update people set code = ?', ['AB-7731'], new PDOException(
        'SQLSTATE[23P01]: ERROR:  conflicting key value violates exclusion constraint "x"'."\n".'DETAIL:  Key (code)=(AB-7731) conflicts with existing key (code)=(AB-7732).',
    ));

    expect(sanitizedMessage($error, $rules))->toEndWith('DETAIL:  Key (code)=(*****) conflicts with existing key (code)=(*****).');
});
