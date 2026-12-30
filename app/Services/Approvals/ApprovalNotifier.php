<?php

namespace App\Services\Approvals;

use App\Enums\TeamRole;
use App\Jobs\AnnounceMigrationRunStarted;
use App\Models\MigrationRun;
use App\Models\MigrationTarget;
use App\Models\QueryRequest;
use App\Models\User;
use App\Notifications\MigrationRunDecided;
use App\Notifications\MigrationRunFinished;
use App\Notifications\MigrationRunSubmitted;
use App\Notifications\MigrationTargetLocked;
use App\Notifications\QueryRequestDecided;
use App\Notifications\QueryRequestFinished;
use App\Notifications\QueryRequestReminder;
use App\Notifications\QueryRequestStopped;
use App\Notifications\QueryRequestSubmitted;
use App\Services\Chat\ChatNotifier;
use Closure;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Fans out request lifecycle notifications. Web (database) channel now;
 * chat channels (Slack / Teams) hook in via ChatNotifier in Phase 8.
 */
class ApprovalNotifier
{
    /** Depth of deferringChat() scopes in progress. */
    private static int $chatDeferrals = 0;

    /**
     * Run $work with the chat messages of a new request held back until the
     * response has been sent. A Slack modal must be answered within three
     * seconds, and posting the card and the direct messages takes longer than
     * that when several are due; Slack would show an error and the user would
     * submit again.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public static function deferringChat(callable $work): mixed
    {
        self::$chatDeferrals++;

        try {
            return $work();
        } finally {
            self::$chatDeferrals--;
        }
    }

    public static function requestSubmitted(QueryRequest $request): void
    {
        $dbas = $request->team->users()
            ->wherePivot('role', TeamRole::Dba->value)
            ->where('users.id', '!=', $request->user_id)
            ->whereNull('users.suspended_at')
            ->get();

        Notification::send($dbas, new QueryRequestSubmitted($request));

        if (self::$chatDeferrals > 0) {
            defer(fn () => app(ChatNotifier::class)->requestSubmitted($request));
        } elseif (class_exists(ChatNotifier::class)) {
            app(ChatNotifier::class)->requestSubmitted($request);
        }
    }

    /**
     * The one-time "still pending" nudge: the team's DBAs and any admin who is
     * a member of the team, in-app and on the chat channels.
     */
    public static function requestReminder(QueryRequest $request): void
    {
        $reviewers = $request->team->users()
            ->where(fn ($query) => $query
                ->where('team_user.role', TeamRole::Dba->value)
                ->orWhere('users.is_admin', true))
            ->where('users.id', '!=', $request->user_id)
            ->get();

        Notification::send($reviewers, new QueryRequestReminder($request));

        app(ChatNotifier::class)->requestReminder($request);
    }

    /**
     * Chat only: the buttons of the earlier message expired while the request
     * is still pending, so the channels get the card again with new tokens.
     */
    public static function chatCardRenewed(QueryRequest $request): void
    {
        app(ChatNotifier::class)->requestCardRenewed($request);
    }

    public static function requestDecided(QueryRequest $request): void
    {
        // A deleted requester (their request was approved before the delete) has no inbox left.
        if (! $request->requester->trashed()) {
            $request->requester->notify(new QueryRequestDecided($request));
        }

        if (class_exists(ChatNotifier::class)) {
            app(ChatNotifier::class)->requestDecided($request);
        }
    }

    public static function requestFinished(QueryRequest $request): void
    {
        if (! $request->requester->trashed()) {
            $request->requester->notify(new QueryRequestFinished($request));
        }

        // The Slack app updates the request's card and replies in its thread.
        app(ChatNotifier::class)->requestFinished($request);
    }

    /**
     * Chat only: a worker picked the approved request up. The Slack app
     * updates the card to "running"; nothing is sent in-app.
     */
    public static function requestStarted(QueryRequest $request): void
    {
        app(ChatNotifier::class)->requestStarted($request);
    }

    /**
     * Chat only: the request was cancelled, pending or running. Who did it is
     * told in-app by requestStopped(); the chat card just states the status.
     */
    public static function requestCancelled(QueryRequest $request): void
    {
        app(ChatNotifier::class)->requestCancelled($request);
    }

    /**
     * Somebody other than the requester stopped the running query: the
     * requester hears about it in-app. Stopping your own query tells you
     * nothing you do not know.
     */
    public static function requestStopped(QueryRequest $request, User $stoppedBy): void
    {
        if ($request->user_id === $stoppedBy->id || $request->requester->trashed()) {
            return;
        }

        $request->requester->notify(new QueryRequestStopped($request, $stoppedBy));
    }

    /*
    |--------------------------------------------------------------------------
    | Migration runs (ADR-031): in-app, e-mail and the team's chat channels.
    |--------------------------------------------------------------------------
    */

    /** The team's active DBAs, except the requester of the run, hear that a run waits. */
    public static function runSubmitted(MigrationRun $run): void
    {
        $dbas = $run->project->team->users()
            ->wherePivot('role', TeamRole::Dba->value)
            ->where('users.id', '!=', $run->requested_by)
            ->whereNull('users.suspended_at')
            ->get();

        Notification::send($dbas, new MigrationRunSubmitted($run));

        self::runChat(fn (ChatNotifier $chat) => $chat->runSubmitted($run));
    }

    /** The one-time "still pending" nudge: the team's DBAs and any admin who is a member of the team. */
    public static function runReminder(MigrationRun $run): void
    {
        $reviewers = $run->project->team->users()
            ->where(fn ($query) => $query
                ->where('team_user.role', TeamRole::Dba->value)
                ->orWhere('users.is_admin', true))
            ->where('users.id', '!=', $run->requested_by)
            ->whereNull('users.suspended_at')
            ->get();

        Notification::send($reviewers, new MigrationRunSubmitted($run, reminder: true));

        self::runChat(fn (ChatNotifier $chat) => $chat->runReminder($run));
    }

    /**
     * Chat only: the buttons of the earlier message expired while the run is
     * still pending, so the channels get the card again with new tokens.
     */
    public static function runCardRenewed(MigrationRun $run): void
    {
        self::runChat(fn (ChatNotifier $chat) => $chat->runCardRenewed($run));
    }

    /**
     * Chat only: the run began to execute, so its card shows "running". Done by
     * a queued job, so the caller, the migration worker, goes on to its target
     * at once.
     */
    public static function runStarted(MigrationRun $run): void
    {
        AnnounceMigrationRunStarted::dispatch($run->id);
    }

    /** Chat only, as for a cancelled request: the Slack app card loses its buttons. */
    public static function runCancelled(MigrationRun $run): void
    {
        self::runChat(fn (ChatNotifier $chat) => $chat->refreshRunCard($run));
    }

    /** Approved or rejected: the requester hears the decision. */
    public static function runDecided(MigrationRun $run): void
    {
        if (! $run->requester->trashed()) {
            $run->requester->notify(new MigrationRunDecided($run));
        }

        self::runChat(fn (ChatNotifier $chat) => $chat->runDecided($run));
    }

    /** The run succeeded, failed or was stopped: the requester hears the outcome. */
    public static function runFinished(MigrationRun $run): void
    {
        if (! $run->requester->trashed()) {
            $run->requester->notify(new MigrationRunFinished($run));
        }

        self::runChat(fn (ChatNotifier $chat) => $chat->runFinished($run));
    }

    /**
     * The target was locked: the team's DBAs, who resolve it, and the run's
     * requester, who is waiting on it, hear about it once each.
     */
    public static function targetLocked(MigrationTarget $target, ?MigrationRun $run = null): void
    {
        $recipients = $target->project->team->users()
            ->wherePivot('role', TeamRole::Dba->value)
            ->whereNull('users.suspended_at')
            ->get();

        if ($run !== null && ! $run->requester->trashed() && ! $run->requester->isSuspended()) {
            $recipients->push($run->requester);
        }

        Notification::send($recipients->unique('id')->values(), new MigrationTargetLocked($target, $run));
    }

    /**
     * The chat side of a run event talks to Slack or Teams: never inside a
     * transaction of the application database. Inside one it waits for the
     * commit and is dropped with a rollback. ChatNotifier logs and swallows its
     * own failures.
     *
     * Not DB::afterCommit(): that waits on the newest transaction of any
     * connection, and a target's transaction can still be open when a run is
     * reported as failed. Purging the target would drop the message with it.
     *
     * @param  Closure(ChatNotifier): void  $send
     */
    private static function runChat(Closure $send): void
    {
        $deliver = fn () => $send(app(ChatNotifier::class));

        $open = app('db.transactions')->callbackApplicableTransactions()
            ->last(fn (DatabaseTransactionRecord $transaction) => $transaction->connection === DB::getDefaultConnection());

        $open === null ? $deliver() : $open->addCallback($deliver);
    }
}
