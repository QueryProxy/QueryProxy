<?php

/*
 * `artisan` for the migration tests, with one thing shortened: how long the
 * failed() hook of a job waits for a target (MigrationReaper). Not a test file.
 *
 *   php tests/Integration/Migrations/worker_process.php <seconds> <artisan command> [arguments]
 */

use App\Services\Migrations\MigrationReaper;
use Symfony\Component\Console\Input\ArgvInput;

require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->when(MigrationReaper::class)->needs('$failureDeadline')->give((int) ($argv[1] ?? 0));

exit($app->handleCommand(new ArgvInput(['artisan', ...array_slice($argv, 2)])));
