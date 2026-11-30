<?php

/*
 * Helper process for the migration integration tests: boots the application
 * against the application database named by DB_CONNECTION / DB_DATABASE in its
 * environment and runs one step through the real MigrationExecutor, exactly as
 * a `migrations` worker would. Not a test file.
 *
 *   php tests/Integration/Migrations/step_process.php <step id> [kill point]
 *
 * Kill points: the process kills itself with SIGKILL (no cleanup, no shutdown
 * handlers, the sockets just close) at
 *
 *   before_commit  the moment the step is about to be written as `committing`
 *                  (the PostgreSQL transaction is open, COMMIT not yet sent)
 *   after_commit   the moment the step is about to be written as `applied`
 *                  (the target has acknowledged the COMMIT)
 *
 * Without a kill point the step simply runs; the test may kill the process from
 * outside (SIGKILL while a statement runs). Output: "DONE" when the executor
 * returned.
 */

use App\Enums\MigrationStepStatus;
use App\Models\MigrationStep;
use App\Services\Migrations\MigrationExecutor;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$step = MigrationStep::findOrFail((int) ($argv[1] ?? 0));
$killAt = (string) ($argv[2] ?? '');

if ($killAt !== '') {
    $watched = match ($killAt) {
        'before_commit' => MigrationStepStatus::Committing->value,
        'after_commit' => MigrationStepStatus::Applied->value,
        default => throw new InvalidArgumentException("Unknown kill point {$killAt}."),
    };

    DB::beforeExecuting(function (string $query, array $bindings) use ($watched, $killAt): void {
        if (! str_starts_with($query, 'update "migration_steps"')) {
            return;
        }

        // The first column of the SET list that carries the new status: `committing` has no other column before it.
        $hit = $killAt === 'before_commit' ? ($bindings[0] ?? null) === $watched : in_array($watched, $bindings, true);

        if ($hit) {
            posix_kill(getmypid(), 9);
            sleep(5);
        }
    });
}

$app->make(MigrationExecutor::class)->execute($step, 'child-'.getmypid());

fwrite(STDOUT, "DONE\n");
