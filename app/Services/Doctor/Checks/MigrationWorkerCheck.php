<?php

namespace App\Services\Doctor\Checks;

use App\Enums\MigrationStepStatus;
use App\Models\MigrationStep;
use App\Services\Doctor\CheckResult;
use App\Services\Doctor\NeedsDatabase;
use App\Services\Migrations\MigrationReaper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The two processes migration management (ADR-031) depends on, and whether a
 * restart would hit a migration now.
 *
 * The migration worker leaves no heartbeat (it is silent for as long as a
 * statement runs), so it is judged by its queue: a job nobody has picked up
 * while no migration is being executed means nobody is consuming. An idle
 * queue says nothing about the worker. The reaper does leave a heartbeat.
 */
class MigrationWorkerCheck extends BaseCheck implements NeedsDatabase
{
    /** Seconds a job may wait, with the worker doing nothing, before it is suspicious. */
    public const GRACE = 60;

    public function name(): string
    {
        return 'migration_worker';
    }

    public function run(): CheckResult
    {
        if (! (bool) config('queryproxy.migrations.enabled')) {
            return $this->skip('Migration management is off (QUERYPROXY_MIGRATIONS_ENABLED).');
        }

        $table = (string) config('queue.connections.migrations.table', 'jobs');

        if (! Schema::connection(config('queue.connections.migrations.connection'))->hasTable($table)) {
            return $this->fail("The queue table \"{$table}\" does not exist; run: php artisan migrate --force");
        }

        $active = MigrationStep::query()
            ->whereIn('status', [MigrationStepStatus::Running->value, MigrationStepStatus::Committing->value]);
        $total = (clone $active)->count();
        // Only a live lease means a worker is on it; the others are what a dead one left behind.
        $running = $active->where('lease_expires_at', '>', now())->count();
        $interrupted = $total - $running;

        // The array cache cannot carry a heartbeat between processes.
        $heartbeatReadable = (string) config('cache.default') !== 'array';

        $problems = array_values(array_filter([
            $this->workerProblem($table, busy: $running > 0),
            $heartbeatReadable ? $this->reaperProblem() : null,
            $running > 0
                ? "{$running} migration(s) running: restarting QueryProxy or its migration worker interrupts them, and the target is locked until a DBA resolves it."
                : null,
            $interrupted > 0
                ? "{$interrupted} migration(s) were interrupted (their lease ran out) and wait for the reaper to settle them."
                : null,
        ]));

        if ($problems !== []) {
            return $this->warn(implode(' ', $problems));
        }

        return $this->ok('No migration job is waiting for a worker and no migration is running; an idle queue does not show that a migration worker is up.'
            .($heartbeatReadable ? '' : ' The reaper was not checked: the array cache cannot carry its heartbeat.'));
    }

    /** @param  bool  $busy  a migration is being executed under a live lease, so jobs wait behind it */
    private function workerProblem(string $table, bool $busy): ?string
    {
        if ($busy) {
            return null;
        }

        $jobs = DB::connection(config('queue.connections.migrations.connection'))
            ->table($table)
            ->where('queue', (string) config('queue.connections.migrations.queue', 'migrations'));

        $threshold = now()->subSeconds(self::GRACE)->getTimestamp();

        // Just picked up, its step not claimed yet. An older reservation proves nothing: a killed worker leaves its job reserved.
        if ((clone $jobs)->where('reserved_at', '>', $threshold)->exists()) {
            return null;
        }

        $waiting = $jobs->whereNull('reserved_at')->where('available_at', '<=', $threshold)->count();

        return $waiting > 0
            ? "{$waiting} migration job(s) have waited more than ".self::GRACE.'s while no migration is being executed; no migration worker seems to be running (php artisan queue:work migrations --queue=migrations).'
            : null;
    }

    private function reaperProblem(): ?string
    {
        $age = MigrationReaper::heartbeatAgeInSeconds();

        if ($age === null) {
            return 'No migration reaper heartbeat recorded; it runs from the scheduler every minute (php artisan schedule:work). Right after a start this is normal for up to a minute.';
        }

        return $age > MigrationReaper::HEARTBEAT_STALE_AFTER
            ? "The last migration reaper pass finished {$age}s ago (expected every 60s). Check the scheduler; if it runs, a stale overlap lock may be holding the reaper back (php artisan schedule:clear-cache)."
            : null;
    }
}
