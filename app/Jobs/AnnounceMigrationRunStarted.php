<?php

namespace App\Jobs;

use App\Models\MigrationRun;
use App\Services\Chat\ChatNotifier;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Shows a migration run as running on its chat card. A job of its own, on the
 * default queue, so that the migration worker never waits for Slack between
 * claiming a step and working on its target.
 */
class AnnounceMigrationRunStarted implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $runId) {}

    public function handle(ChatNotifier $chat): void
    {
        $run = MigrationRun::query()->find($this->runId);

        if ($run !== null) {
            $chat->runStarted($run);
        }
    }
}
