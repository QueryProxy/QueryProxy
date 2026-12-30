<?php

use App\Enums\DbDriver;
use App\Services\Sql\SqlInspector;

test('a line comment before the ";" does not swallow the separator', function (?DbDriver $driver, string $comment) {
    $inspector = app(SqlInspector::class);
    $first = "UPDATE a SET x = 1 WHERE id = 1 {$comment} first";
    $second = "UPDATE a SET x = 2 WHERE id = 2 {$comment} second";

    $result = $inspector->inspect("BEGIN; {$first}\n; {$second}\n; COMMIT;", $driver);

    expect($result->violations)->toBe([])
        ->and($result->preparedSql())->toBe("{$first}\n;\n{$second}")
        // The executor splits the stored SQL again: it has to find both.
        ->and($inspector->splitStatements($result->preparedSql()))->toBe([$first, $second]);
})->with([
    'pgsql' => [DbDriver::Pgsql, '--'],
    'mysql' => [DbDriver::Mysql, '--'],
    'mysql, "#"' => [DbDriver::Mysql, '#'],
    'mariadb, "#"' => [DbDriver::Mariadb, '#'],
    'sqlsrv' => [DbDriver::Sqlsrv, '--'],
    'sqlite' => [DbDriver::Sqlite, '--'],
    'no driver' => [null, '--'],
]);

test('a single statement is stored without a separator', function () {
    expect(app(SqlInspector::class)->inspect('UPDATE a SET x = 1 WHERE id = 1 -- only', DbDriver::Pgsql)->preparedSql())
        ->toBe('UPDATE a SET x = 1 WHERE id = 1 -- only');
});
