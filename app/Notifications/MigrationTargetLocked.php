<?php

namespace App\Notifications;

use App\Enums\MailEvent;
use App\Models\MigrationRun;
use App\Models\MigrationTarget;
use App\Notifications\Concerns\DeliversByMail;
use App\Notifications\Concerns\DescribesMigrationRun;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * To the team's DBAs and the run's requester: a failed or interrupted
 * migration stopped the run and locked the target until a DBA resolves it.
 */
class MigrationTargetLocked extends Notification implements ShouldQueue
{
    use DeliversByMail, DescribesMigrationRun, Queueable;

    public function __construct(public MigrationTarget $target, public ?MigrationRun $run = null) {}

    protected function mailEvent(): MailEvent
    {
        return MailEvent::MigrationTargetLocked;
    }

    private function describe(): string
    {
        return sprintf('%s of project %s', $this->target->connection->name, $this->target->project->name);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = $this->mailMessage('A migration target is locked')
            ->line(sprintf('%s is locked: a migration failed or was interrupted, and no new run can open until a DBA resolves it.', $this->mailText($this->describe())));

        return $this->mailClosing($message->action('Open the run', $this->run ? $this->runUrl($this->run) : url('/migrations')));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'migration_target_id' => $this->target->id,
            'migration_run_id' => $this->run?->id,
            'url' => $this->run ? $this->runUrl($this->run) : url('/migrations'),
            'kind' => 'locked',
            'message' => sprintf('%s is locked and needs a DBA to resolve it', $this->describe()),
        ];
    }
}
