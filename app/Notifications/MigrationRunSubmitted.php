<?php

namespace App\Notifications;

use App\Enums\MailEvent;
use App\Models\MigrationRun;
use App\Notifications\Concerns\DeliversByMail;
use App\Notifications\Concerns\DescribesMigrationRun;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * To the reviewers: a migration run is waiting for a decision, or (reminder)
 * still is. A reminder is governed by the same e-mail choice as the one for
 * query requests.
 */
class MigrationRunSubmitted extends Notification implements ShouldQueue
{
    use DeliversByMail, DescribesMigrationRun, Queueable;

    public function __construct(public MigrationRun $run, public bool $reminder = false) {}

    protected function mailEvent(): MailEvent
    {
        return $this->reminder ? MailEvent::RequestReminder : MailEvent::MigrationRunSubmitted;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $run = $this->run;

        $message = $this->mailMessage(sprintf($this->reminder
            ? 'Reminder: migration run #%d is still waiting for review'
            : 'Migration run #%d is waiting for review', $run->id))
            ->line(sprintf(
                '%s requested a %s.%s',
                $this->mailText($run->requester->name),
                $this->mailText($this->runSummary($run)),
                $this->reminder ? ' It has been waiting for review for '.$run->created_at->diffForHumans(syntax: true).'.' : '',
            ));

        return $this->mailClosing($message->action('Review the run', $this->runUrl($run)));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'migration_run_id' => $this->run->id,
            'url' => $this->runUrl($this->run),
            'kind' => $this->reminder ? 'reminder' : 'submitted',
            'message' => sprintf(
                '%s run #%d from %s: %s%s',
                $this->reminder ? 'Reminder, still waiting for review:' : 'Waiting for review:',
                $this->run->id,
                $this->run->requester->name,
                $this->runSummary($this->run),
                $this->reminder ? ' (waiting for '.$this->run->created_at->diffForHumans(syntax: true).')' : '',
            ),
        ];
    }
}
