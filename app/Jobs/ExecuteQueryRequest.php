<?php

namespace App\Jobs;

use App\Enums\QueryRequestStatus;
use App\Enums\StatementType;
use App\Jobs\Middleware\LimitConnectionConcurrency;
use App\Models\QueryRequest;
use App\Services\Approvals\ApprovalNotifier;
use App\Services\Execution\BackendCanceller;
use App\Services\Execution\QueryExecutor;
use App\Services\Masking\ErrorMessageSanitizer;
use App\Services\Metrics\MetricsRecorder;
use App\Support\ProcessDeadline;
use Illuminate\Contracts\Queue\Interruptible;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs one approved request on its target.
 *
 * The job's timeout is enforced by Laravel's handler: it fails the request and
 * ends the worker. That handler is PHP, so it cannot run while a call into the
 * target (connecting, preparing the session, a statement, COMMIT, the next rows
 * of a result) does not return, and a frozen target never returns it. Behind
 * the handler stands ProcessDeadline::backstop(): a few seconds later the
 * process is killed, the supervisor starts a new one, and the job stays
 * reserved until `retry_after`, when it is failed for its spent attempt, never
 * run again. On PID 1 of a container there is no backstop (ProcessDeadline).
 */
class ExecuteQueryRequest implements Interruptible, ShouldQueue
{
    use Queueable;

    /**
     * Seconds past its timeout after which the process of a run that has not
     * returned is killed. Less than what `retry_after` and the connection slot
     * add to the timeout (30), so it is gone before either is given to another.
     */
    public const DEADLINE_GRACE = 5;

    /** Added to the error of a write that is failed here, without the run having recorded an outcome. */
    public const UNKNOWN_WRITE_NOTE = 'The outcome of this write was not recorded, so it may have been applied on the target database. Check the target before submitting it again.';

    public int $tries = 1;

    public int $timeout;

    public function __construct(public QueryRequest $request)
    {
        $this->onQueue('queries');
        $this->timeout = (int) config('queryproxy.execution_timeout', 300);
    }

    public function handle(QueryExecutor $executor): void
    {
        $request = $this->request->fresh();

        // Chat shows "running" only for a request this job is about to claim;
        // a duplicate copy of an already settled request stays silent.
        if (in_array($request->status, [QueryRequestStatus::Queued, QueryRequestStatus::Approved], true)) {
            ApprovalNotifier::requestStarted($request);
        }

        // Only a queue worker may be killed: a sync job runs in the process
        // that dispatched it, a web request included.
        if ($this->job === null || $this->job instanceof SyncJob) {
            $executor->execute($request);

            return;
        }

        if (getmypid() === 1) {
            Log::warning('The query worker runs as process 1 of its container, where a run that hangs on a frozen target cannot be ended. Run it under an init process (docker run --init, `init: true` in Compose) or under supervisord.');
        }

        ProcessDeadline::backstop($this->timeout + self::DEADLINE_GRACE, fn () => $executor->execute($request));
    }

    /**
     * The worker tells the running job about a signal before it acts on it. On
     * SIGALRM, its own job timeout, the handler is running and takes over: it
     * deletes the job and records the failure, and the backstop must not strike
     * in between, or nothing would be left to settle the request. A stop signal
     * (SIGTERM, SIGINT, SIGQUIT) leaves the job running, and its limit with it.
     */
    public function interrupted(int $signal): void
    {
        if ($signal === SIGALRM) {
            ProcessDeadline::disarm();
        }
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new LimitConnectionConcurrency];
    }

    /**
     * Put this request back on the queue to start again after $delay seconds
     * and drop the current copy.
     *
     * release() is not used: it counts as an attempt, and with tries = 1 the
     * next pick-up would be failed as having exceeded them. A fresh copy
     * starts at zero attempts. Dispatching before deleting means a crash in
     * between leaves two copies, which the executor's conditional claim
     * already handles (only one can start the request).
     */
    public function requeue(int $delay): void
    {
        $copy = new self($this->request);
        $copy->onConnection($this->connection)->onQueue($this->queue)->delay($delay);

        dispatch($copy);

        $this->job?->delete();
    }

    /**
     * Safety net: mark the request failed if the job dies outside execute().
     * Conditional update so a duplicate job copy can never flip a request
     * another worker already completed.
     *
     * The stored message goes through the same redact-and-mask path as
     * execute()'s own failures; the raw exception text only reaches the log.
     * When the update wins, the failure is audited and the requester notified,
     * exactly as execute() would have done, and the statement still running on
     * the target (if its session was recorded) is cancelled.
     *
     * A write that is still running here, after the job's timeout or a lost
     * worker, is said to be possibly applied: nobody recorded how it ended. A
     * statement the target refused is recorded by execute() and never gets here.
     */
    public function failed(?Throwable $exception): void
    {
        // Laravel's timeout handler calls this while the run is still on the
        // stack: what follows must not be cut short by its backstop. The one
        // call into the target below is bounded by itself (BackendCanceller).
        ProcessDeadline::disarm();

        Log::error('Query job failed.', [
            'query_request_id' => $this->request->id,
            'exception' => $exception ? $exception::class : null,
            'message' => $exception?->getMessage(),
        ]);

        $message = $this->safeMessage($exception);

        // The session the run was using on the target, read before the update
        // below clears it.
        $session = QueryRequest::whereKey($this->request->id)
            ->where('status', QueryRequestStatus::Running)
            ->first(['id', 'connection_id', 'type', 'backend_pid', 'backend_session']);

        // $session is read only while the request is running: a request that
        // never started has sent nothing.
        if ($session?->type === StatementType::Write) {
            $message .= ' '.self::UNKNOWN_WRITE_NOTE;
        }

        $updated = QueryRequest::whereKey($this->request->id)
            ->whereIn('status', [
                QueryRequestStatus::Queued,
                QueryRequestStatus::Approved,
                QueryRequestStatus::Running,
            ])
            ->update([
                'status' => QueryRequestStatus::Failed,
                'backend_pid' => null,
                'backend_session' => null,
                'error_message' => $message,
            ]);

        if ($updated === 0) {
            return;
        }

        try {
            $request = QueryRequest::findOrFail($this->request->id);

            app(MetricsRecorder::class)->requestEntered(QueryRequestStatus::Failed, $request->type);

            audit()->record('request.execution_failed', actor: $request->reviewer, request: $request, metadata: [
                'error' => $message,
                'source' => 'job_failed',
            ]);

            ApprovalNotifier::requestFinished($request);
        } catch (Throwable $e) {
            Log::error('Recording a failed job request failed.', [
                'query_request_id' => $this->request->id,
                'exception' => $e::class,
            ]);
        }

        // The worker is gone (or about to be) but the statement may still be
        // running on the target, holding locks and a connection slot until the
        // database's own timeout. Cancel it the way a user's stop does. Last:
        // a target that does not answer takes seconds, and the record of the
        // failure must not depend on this process lasting that long.
        $this->cancelOnTarget($session);
    }

    /**
     * Best effort: ask the target to stop the statement of a run this job
     * has just failed. Never throws.
     */
    private function cancelOnTarget(?QueryRequest $session): void
    {
        if ($session === null || $session->backend_pid === null) {
            return;
        }

        try {
            app(BackendCanceller::class)->cancel(
                $session->connection,
                $session->backend_pid,
                $session->backend_session,
                $session->runsAsReader(),
            );
        } catch (Throwable $e) {
            Log::warning('Could not cancel the statement of a failed job on the target.', [
                'query_request_id' => $this->request->id,
                'exception' => $e::class,
            ]);
        }
    }

    /**
     * Redacted and masked message, or the fixed one if that cannot be done.
     */
    private function safeMessage(?Throwable $exception): string
    {
        try {
            return app(ErrorMessageSanitizer::class)->sanitize(
                $exception ?? 'Job failed unexpectedly.',
                $this->request->connection,
            );
        } catch (Throwable) {
            return ErrorMessageSanitizer::FALLBACK_MESSAGE;
        }
    }
}
