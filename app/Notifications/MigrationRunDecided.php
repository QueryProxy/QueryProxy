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

/** To the requester: the run was approved or rejected. */
class MigrationRunDecided extends Notification implements ShouldQueue
{
    use DeliversByMail, DescribesMigrationRun, Queueable;

    public function __construct(public MigrationRun $run) {}

    protected function mailEvent(): MailEvent
    {
        return MailEvent::MigrationRunDecided;
    }

    private function approved(): bool
    {
        return $this->run->status !== MigrationRunStatus::Rejected;
    }

    /** The reviewer's reason is left out of the e-mail; it is read in the app. */
    public function toMail(object $notifiable): MailMessage
    {
        $run = $this->run;
        $verb = $this->approved() ? 'approved' : 'rejected';

        $message = $this->mailMessage(sprintf('Migration run #%d was %s', $run->id, $verb))
            ->line(sprintf(
                'Your %s was %s by %s.',
                $this->mailText($this->runSummary($run)),
                $verb,
                $this->mailText($run->reviewer?->name ?? 'a reviewer'),
            ));

        if (! $this->approved()) {
            $message->line('Open the run to read the reviewer\'s reason.');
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
            'kind' => $this->approved() ? 'approved' : 'rejected',
            'message' => sprintf(
                'Migration run #%d (%s) was %s by %s%s',
                $this->run->id,
                $this->runSummary($this->run),
                $this->approved() ? 'approved' : 'rejected',
                $this->run->reviewer?->name ?? 'a reviewer',
                $this->approved() ? '' : ': '.$this->run->rejection_reason,
            ),
        ];
    }
}
