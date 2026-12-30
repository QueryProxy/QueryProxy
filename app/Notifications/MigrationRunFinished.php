<?php

namespace App\Notifications;

use App\Enums\MailEvent;
use App\Enums\MigrationRunStatus;
use App\Models\MigrationRun;
use App\Notifications\Concerns\DeliversByMail;
use App\Notifications\Concerns\DescribesMigrationRun;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** To the requester: the run succeeded, failed or was stopped. */
class MigrationRunFinished extends Notification implements ShouldQueue
{
    use DeliversByMail, DescribesMigrationRun, Queueable;

    public function __construct(public MigrationRun $run) {}

    protected function mailEvent(): MailEvent
    {
        return MailEvent::MigrationRunFinished;
    }

    private function outcome(): string
    {
        return match ($this->run->status) {
            MigrationRunStatus::Succeeded => 'completed',
            MigrationRunStatus::Stopped => 'was stopped',
            default => 'failed',
        };
    }

    /** Neither the error text nor a step's detail is e-mailed; both are read in the app. */
    public function toMail(object $notifiable): MailMessage
    {
        $run = $this->run;

        $message = $this->mailMessage(sprintf('Migration run #%d %s', $run->id, $this->outcome()))
            ->line(sprintf('Your %s %s.', $this->mailText($this->runSummary($run)), $this->outcome()));

        if ($run->status !== MigrationRunStatus::Succeeded) {
            $message->line('Open the run to see what happened and what the target needs.');
        }

        return $this->mailClosing($message->action('Open the run', $this->runUrl($run)));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'migration_run_id' => $this->run->id,
            'url' => $this->runUrl($this->run),
            'kind' => match ($this->run->status) {
                MigrationRunStatus::Succeeded => 'completed',
                MigrationRunStatus::Stopped => 'stopped',
                default => 'failed',
            },
            'message' => sprintf('Migration run #%d (%s) %s', $this->run->id, $this->runSummary($this->run), $this->outcome()),
        ];
    }
}
