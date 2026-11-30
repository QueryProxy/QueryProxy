<?php

namespace App\Console\Commands;

use App\Services\Migrations\MigrationReaper;
use Illuminate\Console\Command;

/**
 * Settles migration steps whose worker is gone and wakes runs whose chain broke
 * (ADR-031). Scheduled every minute; does nothing while migration management
 * is switched off.
 */
class ReapMigrationsCommand extends Command
{
    protected $signature = 'migrations:reap';

    protected $description = 'Settle orphaned migration steps and re-dispatch stuck migration runs';

    public function handle(MigrationReaper $reaper): int
    {
        if (! config('queryproxy.migrations.enabled')) {
            return self::SUCCESS;
        }

        $result = $reaper->reap();

        $this->info("Settled {$result['settled']} step(s), {$result['deferred']} deferred, {$result['redispatched']} run(s) woken.");

        return self::SUCCESS;
    }
}
