<?php

namespace App\Services\Execution;

use App\Enums\DbDriver;
use App\Enums\QueryRequestStatus;
use App\Enums\StatementType;
use App\Models\Connection;
use App\Models\QueryRequest;
use App\Services\Approvals\ApprovalNotifier;
use App\Services\Connections\DynamicConnectionFactory;
use App\Services\Masking\ErrorMessageSanitizer;
use App\Services\Masking\Masker;
use App\Services\Metrics\MetricsRecorder;
use App\Services\Sql\SqlInspector;
use Illuminate\Database\Connection as DatabaseConnection;
use Illuminate\Database\LostConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Runs an approved query request against its target database.
 *
 * Read requests stream row-by-row through a database cursor into an NDJSON
 * file on the configured storage disk, masking each row before it is written,
 * so memory stays constant regardless of result size (ADR-003) and unmasked
 * data never touches the result store.
 */
class QueryExecutor
{
    /**
     * MySQL / MariaDB sql_mode flags that change how the server reads string
     * literals: NO_BACKSLASH_ESCAPES stops a backslash from escaping a quote
     * and ANSI_QUOTES turns "..." from a string into an identifier. The guard
     * reads SQL with the default mode, so on a session carrying either flag
     * the statements the guard approved are not the statements that run.
     *
     * @var list<string>
     */
    private const LEXER_ALTERING_SQL_MODES = ['NO_BACKSLASH_ESCAPES', 'ANSI_QUOTES'];

    /** What the user sees when the database itself refused a write in the read-only session. */
    private const READ_ONLY_SESSION_REFUSAL_MESSAGE = 'This statement tried to change data, but read requests run in a read-only database session. '.
        'Submit it as a write request if the change is intended.';

    public function __construct(
        private DynamicConnectionFactory $factory,
        private SqlInspector $inspector,
        private Masker $masker,
        private ErrorMessageSanitizer $errors,
        private TargetSession $session,
        private ResultStreamer $streamer,
        private BackendCanceller $canceller,
        private MetricsRecorder $metrics,
    ) {}

    public function execute(QueryRequest $request): void
    {
        // Conditional claim: with duplicate job copies (queue re-reservation,
        // double dispatch) only one worker wins; the rest exit silently.
        $claimed = QueryRequest::whereKey($request->id)
            ->whereIn('status', [QueryRequestStatus::Queued, QueryRequestStatus::Approved])
            ->update([
                'status' => QueryRequestStatus::Running,
                'executed_at' => now(),
            ]);

        if ($claimed === 0) {
            return;
        }

        $request->refresh();

        $this->metrics->requestEntered(QueryRequestStatus::Running, $request->type);

        // The masker may be shared by the runs of one worker: start this run's
        // masked-value count from zero.
        $this->masker->takeMaskedTally();

        $connection = $request->connection;

        $start = hrtime(true);
        $settled = false;
        $owned = false;
        $refusedByGuard = false;

        try {
            // The immutable log records the SQL that actually runs: query_requests
            // rows are mutable and cascade-deletable, the audit trail is not.
            // Inside the try: a run that cannot be recorded sends nothing, and is
            // failed here rather than by the job, which could not tell that.
            audit()->record('request.execution_started', actor: $request->reviewer, request: $request, sql: $request->sql_prepared);

            // The duration is the run's own, without the time the record took.
            $start = hrtime(true);

            // The guard ran when the request was submitted, possibly by an
            // older release: judge every request again, reads and writes,
            // before anything is sent to the target. This comes before the SQL
            // is split, so that text the splitter would not take is still
            // recorded as a refusal of the guard.
            $refusal = $this->currentGuardRefusal($request);

            if ($refusal !== null) {
                $refusedByGuard = true;

                throw $refusal;
            }

            $statements = $this->inspector->splitStatements($request->sql_prepared);

            if ($statements === []) {
                throw new RuntimeException('No executable statements in prepared SQL.');
            }

            $isRead = $request->type === StatementType::Read && count($statements) === 1;

            // Inside the try: resolving an external secret reference (ADR-028)
            // can fail, and that has to end the request as failed.
            $connectionName = $this->factory->configure($connection);

            $this->assertDefaultQuoting($connection, $connectionName);

            if (! $isRead) {
                $this->assertWritableDefaultDatabase($connection, $connectionName);
            }

            // Reads log in as the connection's read-only identity when it has
            // one; everything else uses the main identity.
            $readConnectionName = $connectionName;

            if ($isRead && $connection->hasReadCredentials() && $connection->driver !== DbDriver::Sqlite) {
                $readConnectionName = $this->factory->configureRead($connection);
                $this->assertDefaultQuoting($connection, $readConnectionName);
            }

            $outcome = $isRead
                ? $this->executeRead($request, $readConnectionName, $statements[0])
                : $this->executeWrite($request, $connectionName, $statements);

            $durationMs = intdiv(hrtime(true) - $start, 1_000_000);

            // Conditional transition: if the query outlived the queue's
            // retry_after window, the job's failed() handler (or another
            // worker) may already have moved the request on. Never overwrite
            // that verdict — the results land only while we still own the run.
            $completed = QueryRequest::whereKey($request->id)
                ->where('status', QueryRequestStatus::Running)
                ->update([
                    ...$outcome,
                    'status' => QueryRequestStatus::Completed,
                    'backend_pid' => null,
                    'backend_session' => null,
                    'duration_ms' => $durationMs,
                ]);

            // From here on the request's state is final either way; anything
            // that throws below is bookkeeping, not a query failure.
            $settled = true;

            if ($completed === 0) {
                $this->discardLateCompletion($request, $outcome, $durationMs, $isRead);

                return;
            }

            $owned = true;
            $request->refresh();

            $this->metrics->requestEntered(QueryRequestStatus::Completed, $request->type);
            $this->metrics->executionFinished($request, $durationMs);
            $this->metrics->maskedValues($this->masker->takeMaskedTally());

            audit()->record('request.execution_completed', actor: $request->reviewer, request: $request, metadata: [
                'duration_ms' => $request->duration_ms,
                'affected_rows' => $request->affected_rows,
                'result_rows' => $request->result_row_count,
            ]);
        } catch (Throwable $e) {
            // Driver errors can echo the connection host / username / database
            // (fields we encrypt at rest) and the row values involved — redact
            // and mask them like result data before anything user- or
            // auditor-visible; the full exception goes to the log.
            $safeMessage = $this->errors->sanitize($e, $connection);

            if ($settled) {
                Log::error('Query execution finished, but recording its outcome failed.', [
                    'query_request_id' => $request->id,
                    'exception' => $e::class,
                    'message' => $e->getMessage(),
                ]);

                return;
            }

            Log::warning('Query execution failed.', array_filter([
                'query_request_id' => $request->id,
                'exception' => $e::class,
                'message' => $e->getMessage(),
                'previous' => $e->getPrevious()?->getMessage(),
            ], fn ($value) => $value !== null));

            $durationMs = intdiv(hrtime(true) - $start, 1_000_000);

            // Same ownership rule as the success path: a late driver error must
            // not overwrite the verdict (and error message) of whoever moved
            // the request out of Running first, e.g. the job's failed() handler.
            $failed = QueryRequest::whereKey($request->id)
                ->where('status', QueryRequestStatus::Running)
                ->update([
                    'status' => QueryRequestStatus::Failed,
                    'backend_pid' => null,
                    'backend_session' => null,
                    'duration_ms' => $durationMs,
                    'error_message' => $safeMessage,
                ]);

            if ($failed === 0) {
                $this->recordLateFailure($request, $durationMs, $safeMessage);

                return;
            }

            $owned = true;
            $request->refresh();

            $this->metrics->requestEntered(QueryRequestStatus::Failed, $request->type);
            $this->metrics->executionFinished($request, $durationMs);

            audit()->record('request.execution_failed', actor: $request->reviewer, request: $request, metadata: array_filter([
                'error' => $safeMessage,
                // QueryProxy refused to send the SQL: not the database's refusal.
                'refused_by' => $refusedByGuard ? 'guard' : null,
            ], fn ($value) => $value !== null));
        } finally {
            $this->factory->purge($connection);

            // Only the run that settled the request announces it. When the run
            // finished late, whoever moved the request out of Running (the
            // job's failed() handler, another worker) already did.
            if ($owned) {
                ApprovalNotifier::requestFinished($request->fresh());
            }
        }
    }

    /**
     * The run finished after the request left the Running state: drop what
     * it produced and leave an audit trace instead of a completion record.
     *
     * A write may already be committed on the target database; rolling it
     * back is not possible from here, so the audit entry says so explicitly.
     *
     * @param  array<string, mixed>  $outcome
     */
    private function discardLateCompletion(QueryRequest $request, array $outcome, int $durationMs, bool $isRead): void
    {
        $resultDiscarded = $isRead;

        if (isset($outcome['result_disk'], $outcome['result_path'])) {
            // A storage failure must not cost the audit trail; the leftover
            // file is unreachable (no result_path) and expires via results:prune.
            // Disks configured with 'throw' => false report a failed delete
            // by returning false; the others throw.
            $exception = null;

            try {
                $resultDiscarded = Storage::disk($outcome['result_disk'])->delete($outcome['result_path']) === true;
            } catch (Throwable $e) {
                $resultDiscarded = false;
                $exception = $e::class;
            }

            if (! $resultDiscarded) {
                Log::warning('Late query result could not be deleted from the result store.', array_filter([
                    'query_request_id' => $request->id,
                    'result_path' => $outcome['result_path'],
                    'exception' => $exception,
                ], fn ($value) => $value !== null));
            }
        }

        $currentStatus = $this->currentStatus($request);

        Log::warning('Query execution finished after the request left the running state; outcome not recorded.', [
            'query_request_id' => $request->id,
            'result_discarded' => $isRead ? $resultDiscarded : null,
            'status' => $currentStatus,
            'duration_ms' => $durationMs,
        ]);

        audit()->record('execution.late_completion', actor: $request->reviewer, request: $request, metadata: array_filter([
            'duration_ms' => $durationMs,
            'status' => $currentStatus,
            'result_discarded' => $isRead ? $resultDiscarded : null,
            'write_committed' => $isRead ? null : true,
            'affected_rows' => $outcome['affected_rows'] ?? null,
        ], fn ($value) => $value !== null));
    }

    /**
     * The run errored after the request left the Running state: keep the
     * existing verdict and record the late error as a late completion.
     */
    private function recordLateFailure(QueryRequest $request, int $durationMs, string $safeMessage): void
    {
        // The error a user's stop causes (the database reports the cancelled
        // statement as a failure) is the stop itself, already audited as
        // execution.cancelled; it is not a late completion.
        if ($this->currentStatus($request) === QueryRequestStatus::Cancelled->value) {
            Log::info('Query execution ended with an error after the request was stopped.', [
                'query_request_id' => $request->id,
                'duration_ms' => $durationMs,
            ]);

            return;
        }

        audit()->record('execution.late_completion', actor: $request->reviewer, request: $request, metadata: [
            'duration_ms' => $durationMs,
            'status' => $this->currentStatus($request),
            'failed' => true,
            'error' => $safeMessage,
        ]);
    }

    /**
     * The request's status as stored right now, as its raw string value.
     */
    private function currentStatus(QueryRequest $request): ?string
    {
        $status = QueryRequest::whereKey($request->id)->value('status');

        return $status instanceof QueryRequestStatus ? $status->value : $status;
    }

    /**
     * Why the current guard will not run this approved request, or null when it
     * reads the SQL the way it was approved: accepted under the request rules,
     * with the same type, the same DDL flag and no more statements than the
     * approver saw. The stored SQL is only judged here, never rewritten: a
     * LIMIT the guard added at submission is part of it and passes as written.
     *
     * A request labelled "read" whose SQL now reads as a write is reported as
     * that, whatever else the guard holds against it.
     */
    private function currentGuardRefusal(QueryRequest $request): ?RuntimeException
    {
        $sql = (string) $request->sql_prepared;

        // Submission strips BEGIN / COMMIT from the stored SQL; put them back
        // around an atomic request. The ";" before COMMIT has its own line so
        // that a trailing line comment cannot swallow it.
        if ($request->is_transaction || $request->statement_count > 1) {
            $sql = "BEGIN;\n{$sql}\n;\nCOMMIT";
        }

        $inspection = $this->inspector->inspect($sql, $request->connection->driver);
        $count = count($inspection->statements);

        if ($request->type === StatementType::Read && $inspection->type() === StatementType::Write) {
            return new MislabelledReadException;
        }

        $violations = $inspection->violations;

        // A refused SQL Server batch is reported by quoting the token the guard
        // stopped at, which may be a string literal or a name out of the SQL.
        // The message is stored and shown to people who may not see either.
        // Only these two messages carry a token; any other quoted text is the
        // guard's own advice and has to stay readable.
        if ($request->connection->driver === DbDriver::Sqlsrv) {
            $violations = preg_replace(
                '/(?<=expects a statement before )".*"(?= and cannot tell)|".*"(?= is not a statement QueryProxy knows)/s',
                '?',
                $violations,
            );
        }

        $reason = match (true) {
            ! $inspection->passes() => implode(' ', $violations),
            $inspection->type() !== $request->type => sprintf(
                'It was approved as a %s request, but the SQL now reads as a %s request.',
                $request->type->value,
                $inspection->type()->value,
            ),
            $inspection->hasDdl() !== $request->is_ddl => $request->is_ddl
                ? 'It was approved as changing the schema (DDL), but the SQL now reads as not doing so.'
                : 'It was approved as not changing the schema, but the SQL now reads as doing so (DDL).',
            $count > $request->statement_count => sprintf(
                'The number of statements approved was %d, but the SQL now reads as %d.',
                $request->statement_count,
                $count,
            ),
            default => null,
        };

        return $reason === null ? null : new RuntimeException(
            'The current SQL guard refuses this approved request, so nothing was sent to the database. '.
            "Reason: {$reason} Submit the request again so that it is checked and approved under the current rules.",
        );
    }

    /**
     * Refuse to run on a MySQL / MariaDB session whose sql_mode changes how
     * quotes and backslashes are read. The session's mode is read on the very
     * connection the request then runs on; it is never changed here. The
     * connection already overrides the session's sql_mode with a fixed strict
     * set when it connects (Laravel's `strict` option), so a server or user
     * default cannot be what put the flag there: it was applied after connect.
     * Other drivers have no such mode and are not checked.
     *
     * @throws RuntimeException when the session's sql_mode carries a flag in
     *                          LEXER_ALTERING_SQL_MODES
     */
    private function assertDefaultQuoting(Connection $connection, string $connectionName): void
    {
        if (! in_array($connection->driver, [DbDriver::Mysql, DbDriver::Mariadb], true)) {
            return;
        }

        $sqlMode = (string) DB::connection($connectionName)->scalar('SELECT @@SESSION.sql_mode');
        $flags = array_map(fn (string $flag) => strtoupper(trim($flag)), explode(',', $sqlMode));
        $found = array_values(array_intersect(self::LEXER_ALTERING_SQL_MODES, $flags));

        if ($found !== []) {
            throw new RuntimeException(sprintf(
                'Refusing to run: the %s session sql_mode includes %s, which changes how quotes and backslashes are read, '.
                'so QueryProxy cannot vouch that the SQL it checked is the SQL the server would run. '.
                'QueryProxy sets a fixed sql_mode when it opens the connection, so the server\'s or the connection user\'s default sql_mode is not what set %s; '.
                'it was applied after connecting, for example by a proxy or connection pooler that rewrites session variables or by something else that changes the session. '.
                'Find what sets it, remove it, and re-run the request.',
                $connection->driver->label(),
                implode(' and ', $found),
                count($found) > 1 ? 'these flags' : 'this flag',
            ));
        }
    }

    /**
     * Refuse to run a write on a MySQL / MariaDB session whose default
     * database is the server's own `mysql` system schema.
     *
     * The guard rejects a write that names the system schema, but a table
     * name without a schema resolves against the session's default database:
     * with `mysql` as the default, "UPDATE user SET ..." edits the account
     * table. The default is read on the very connection the write then runs
     * on, before its first statement, and it is never changed here — the
     * operator has to point the connection at the application database. A
     * session with no default database (NULL) cannot resolve a bare name and
     * passes. Reads and the other drivers are not checked; the guard already
     * rejects what a read could reach through the system schema.
     *
     * @throws RuntimeException when the session's default database is `mysql`
     */
    private function assertWritableDefaultDatabase(Connection $connection, string $connectionName): void
    {
        if (! in_array($connection->driver, [DbDriver::Mysql, DbDriver::Mariadb], true)) {
            return;
        }

        $database = DB::connection($connectionName)->scalar('SELECT DATABASE()');

        if (is_string($database) && strtolower($database) === 'mysql') {
            // The message avoids the schema's own name on purpose: the error
            // sanitizer redacts the connection's database name, and on this
            // very connection that name is the one it would blank out.
            throw new RuntimeException(sprintf(
                'Refusing to run a write: the default database of the %s connection is the server\'s system schema, '.
                'so a table name without a schema in the SQL would resolve inside it, and QueryProxy cannot vouch '.
                'that the statement touches only application data. '.
                'Change the connection\'s default database to the application database and re-run the request.',
                $connection->driver->label(),
            ));
        }
    }

    /**
     * Stream a read query into the result store.
     *
     * @return array<string, mixed> result attributes for the request row,
     *                              persisted only if the run still owns it
     */
    private function executeRead(QueryRequest $request, string $connectionName, string $sql): array
    {
        $disk = $this->resultDisk();
        $path = sprintf('results/%d/%d.ndjson', $request->team_id, $request->id);
        $rules = $this->masker->rulesFor($request->connection);

        $temp = tmpfile() ?: throw new RuntimeException('Could not create temporary result file.');

        // Absolute row ceiling, enforced regardless of what the SQL says:
        // even a query that dodges the LIMIT guard (dialect quirks, SHOW,
        // EXPLAIN, ...) can never stream more than the hard cap.
        $hardLimit = max(1, (int) config('queryproxy.select_hard_limit', 10000));

        $db = DB::connection($connectionName);
        $driver = $request->connection->driver;
        $sessionOpened = false;
        $backendSession = null;

        try {
            $columns = [];
            $rowCount = 0;
            $truncated = false;

            // The database itself refuses writes (and long statements) for the
            // length of the read, whatever the SQL says.
            $sessionOpened = true;
            $this->session->beginReadOnly($db, $driver);
            $backendSession = $this->recordBackendPid($request, $db, $driver);
            $this->refuseReconnect($db);

            // Rows are pulled from the server one at a time (see
            // ResultStreamer), so peak memory does not grow with the result.
            $rows = $this->streamer->rows($db, $driver, $sql, $hardLimit, ['query_request_id' => $request->id]);

            foreach ($rows as $row) {
                if ($rowCount >= $hardLimit) {
                    $truncated = true;

                    break;
                }

                $row = (array) $row;

                if ($rowCount === 0) {
                    $columns = array_keys($row);
                }

                $masked = $this->masker->maskRow($row, $rules);

                fwrite($temp, json_encode(array_values($masked), JSON_UNESCAPED_UNICODE, 512)."\n");
                $rowCount++;
            }

            // MySQL / MariaDB keep producing a cut-off result, and freeing an
            // unbuffered statement reads whatever is left: time (and the
            // connection slot) would depend on the size of the table. Ask the
            // server to abort the statement first, so there is next to nothing
            // left to read. The transaction is read-only, so ending it with a
            // rollback instead of a commit changes nothing.
            $abortedAtCeiling = $truncated
                && $backendSession !== null
                && in_array($driver, [DbDriver::Mysql, DbDriver::Mariadb], true)
                && $this->canceller->cancel($request->connection, $backendSession['pid'], $backendSession['token'], $request->runsAsReader());

            // Stop reading at the ceiling and free the statement / cursor
            // before the transaction ends: an unbuffered result left open
            // would make the COMMIT fail.
            unset($rows);

            $this->session->endReadOnly($db, commit: ! $abortedAtCeiling);
            $sessionOpened = false;

            rewind($temp);
            Storage::disk($disk)->put($path, $temp);

            return [
                'result_disk' => $disk,
                'result_path' => $path,
                'result_row_count' => $rowCount,
                'result_truncated' => $truncated,
                'result_columns' => json_encode($columns),
            ];
        } catch (Throwable $e) {
            // Free the open result / cursor before the rollback.
            unset($rows);

            if ($sessionOpened) {
                $this->session->endReadOnly($db, commit: false);
            }

            if (TargetSession::isReadOnlyViolation($e)) {
                throw new RuntimeException(self::READ_ONLY_SESSION_REFUSAL_MESSAGE, previous: $e);
            }

            throw $e;
        } finally {
            if (is_resource($temp)) {
                fclose($temp);
            }
        }
    }

    /**
     * Remember the target's id (and start stamp) for the session this run
     * executes on, so a user can stop the statement from another connection
     * (BackendCanceller).
     *
     * Best effort: a run whose id cannot be read or stored simply cannot be
     * stopped by the user; it still runs and still ends at the statement
     * timeout. Stored only while the request is still running here.
     *
     * @return array{pid: int, token: string|null}|null null when the driver has none or it was not read
     */
    private function recordBackendPid(QueryRequest $request, DatabaseConnection $db, DbDriver $driver): ?array
    {
        $session = $this->canceller->identify($db, $driver);

        if ($session === null) {
            return null;
        }

        try {
            QueryRequest::whereKey($request->id)
                ->where('status', QueryRequestStatus::Running)
                ->update(['backend_pid' => $session['pid'], 'backend_session' => $session['token']]);
        } catch (Throwable $e) {
            Log::warning('Could not record the database session id of a running request.', [
                'query_request_id' => $request->id,
                'exception' => $e::class,
            ]);

            return null;
        }

        return $session;
    }

    /**
     * From here on the run must never move to a new session by itself.
     *
     * When the server drops the session (a user's stop on SQL Server ends it,
     * a network cut does too), Laravel reconnects and, outside a transaction,
     * runs the failed statement again on the fresh session: a write the user
     * just stopped would be applied after all, without the limits set on the
     * old session and under a session id nobody recorded. With the reconnector
     * replaced the lost connection surfaces as the run's error instead. The
     * connection is per request and purged afterwards, so nothing needs it back.
     */
    private function refuseReconnect(DatabaseConnection $db): void
    {
        $db->setReconnector(function (): never {
            throw new LostConnectionException('The connection to the target was lost; the statement is not re-run on a new session.');
        });
    }

    /**
     * @throws RuntimeException when a user stopped the request (it is cancelled)
     */
    private function assertNotStopped(QueryRequest $request): void
    {
        if ($this->currentStatus($request) === QueryRequestStatus::Cancelled->value) {
            throw new RuntimeException('The request was stopped before the statement finished; the transaction is rolled back.');
        }
    }

    /**
     * Resolve the result disk, refusing any disk the web server publishes.
     *
     * Result files are only ever meant to be reachable through
     * ResultDownloadController, which enforces QueryRequestPolicy. A publicly
     * visible disk (the shipped `public` disk, or any disk configured with
     * `visibility => public`) serves `results/{team}/{id}.ndjson` over a
     * guessable URL through `storage:link`, which bypasses that policy and
     * exposes every team's masked-or-not rows by walking sequential ids.
     * Refusing to write is the only safe option: the request fails loudly
     * instead of silently publishing.
     *
     * @throws RuntimeException when the configured disk is publicly visible
     */
    private function resultDisk(): string
    {
        $disk = (string) config('queryproxy.result_disk', 'local');

        if ($disk === 'public' || config("filesystems.disks.{$disk}.visibility") === 'public') {
            throw new RuntimeException(sprintf(
                'Refusing to store query results on the "%s" filesystem disk because it is publicly visible. '.
                'Point QUERYPROXY_RESULT_DISK at a private disk (for example "local") and re-run the request.',
                $disk,
            ));
        }

        return $disk;
    }

    /**
     * @param  list<string>  $statements
     * @return array<string, mixed> result attributes for the request row
     */
    private function executeWrite(QueryRequest $request, string $connectionName, array $statements): array
    {
        $connection = DB::connection($connectionName);

        $driver = $request->connection->driver;

        // Multi-statement requests always run atomically; single writes run as-is.
        $transactional = count($statements) > 1 || $request->is_transaction;

        $run = function () use ($request, $connection, $statements, $driver, $transactional): int {
            // Inside the transaction so pgsql can scope the limits with SET LOCAL.
            $this->session->applyLimits($connection, $driver, $transactional);
            $this->recordBackendPid($request, $connection, $driver);
            $this->refuseReconnect($connection);

            $affected = 0;

            foreach ($statements as $statement) {
                $affected += $connection->affectingStatement($statement);

                // A user's stop moves the request out of Running first and only
                // then signals the database. A signal that lands between two
                // statements (or after the last one) finds nothing to cancel,
                // so the run has to notice by itself: throwing here makes the
                // surrounding transaction roll back instead of commit.
                if ($transactional) {
                    $this->assertNotStopped($request);
                }
            }

            return $affected;
        };

        $affected = $transactional ? $connection->transaction($run) : $run();

        return ['affected_rows' => $affected];
    }
}
