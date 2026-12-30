<?php

namespace App\Services\Migrations;

use App\Enums\AuditEvent;
use App\Enums\DbDriver;
use App\Enums\MigrationLockReason;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStatementStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationStopMode;
use App\Enums\MigrationTxMode;
use App\Enums\ProjectMigrationStatus;
use App\Models\MigrationRun;
use App\Models\MigrationStatementExecution;
use App\Models\MigrationStep;
use App\Services\Approvals\ApprovalNotifier;
use App\Services\Connections\DynamicConnectionFactory;
use App\Services\Execution\BackendCanceller;
use App\Services\Execution\TargetSession;
use App\Services\Masking\ErrorMessageSanitizer;
use App\Services\Migrations\Contracts\DispatchesMigrationSteps;
use App\Services\Sql\SqlInspector;
use App\Support\ExecutionTimeout;
use Illuminate\Contracts\Database\LostConnectionDetector;
use Illuminate\Database\Connection as DatabaseConnection;
use Illuminate\Database\LostConnectionException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDO;
use PDOException;
use Throwable;

/**
 * Runs one migration (one step of an approved run) on its target (ADR-031,
 * design "Migration yönetimi — yürütme modeli", sections 4 and 5).
 *
 * The rules that make it safe:
 *
 *  - Claim first. The step moves pending to running with a conditional UPDATE
 *    that also needs the target to be running this run; a second delivery of the
 *    same job gets false and ends without touching the target.
 *  - Intent first. A statement is never sent before its `started` record is
 *    committed in the application database (MigrationStateMachine::beginStatement).
 *    A crash then leaves "recorded, outcome unknown", never "applied, unrecorded".
 *  - A fresh target session per migration, with reconnecting refused (ADR-013):
 *    a dropped connection is an error, never a silent re-run on a new session.
 *    MySQL / MariaDB sessions get the sql_mode check (ADR-012).
 *  - Checksum and guard are verified again before the first statement. A
 *    migration changed since it was published is not run.
 *  - PostgreSQL transactional migrations run in one transaction whose xid is
 *    stored before the first statement, so an interrupted COMMIT can be settled
 *    afterwards. Everything else runs statement by statement, each statement
 *    sent on its own.
 *  - Statements go through a server-side prepare, where the server refuses a
 *    second command. A PostgreSQL statement that needs "?" as an operator is
 *    the one exception (sendStatement()).
 *  - One migration at a time per connection (ConnectionMigrationSlot).
 *  - An outcome that cannot be written (application database down, claim lost,
 *    COMMIT not acknowledged) is abandoned, not guessed: the records stay where
 *    they are for the reaper.
 *
 * A failed step ends the run and locks the target; there is no retry here and
 * no rollback of earlier migrations. The one exception to the lock is a server
 * migrations do not support (UnsupportedMigrationTarget): nothing was sent and
 * the migration is not at fault.
 */
class MigrationExecutor
{
    /** Writes to the application database that follow a statement are repeated this often before the step is abandoned. */
    private const APP_WRITE_ATTEMPTS = 3;

    private const APP_WRITE_PAUSE_MICROSECONDS = 1_500_000;

    /** The slot is held this long between taking it and claiming the step. */
    private const SLOT_LEASE_UNTIL_CLAIM = 120;

    /** Lease of a claimed step beyond its timeout: the worker is given this long to settle the outcome. */
    private const LEASE_SLACK = 30;

    /** PostgreSQL 13 renamed txid_current() to pg_current_xact_id() (xid8). */
    private const PG_XACT_ID_MIN_VERSION = 130000;

    public function __construct(
        private readonly MigrationStateMachine $machine,
        private readonly MigrationLedger $ledger,
        private readonly ConnectionMigrationSlot $slots,
        private readonly DispatchesMigrationSteps $dispatcher,
        private readonly DynamicConnectionFactory $factory,
        private readonly SqlInspector $inspector,
        private readonly TargetSession $session,
        private readonly BackendCanceller $canceller,
        private readonly ErrorMessageSanitizer $errors,
        private readonly LostConnectionDetector $lostConnections,
    ) {}

    /**
     * Run a step.
     *
     * @return bool false when another migration holds the connection's slot and the job should look again later; true otherwise (done, or nothing to do)
     */
    public function execute(MigrationStep $step, string $workerId): bool
    {
        $step = MigrationStep::query()->find($step->id);

        if ($step === null || $step->status !== MigrationStepStatus::Pending) {
            return true;
        }

        $run = $step->run;
        $target = $run->target();
        $connection = $run->connection;

        if ($target === null || $connection === null || ! in_array($run->status, [MigrationRunStatus::Queued, MigrationRunStatus::Running], true)) {
            return true;
        }

        $timeout = ExecutionTimeout::forMigration($step->timeout_seconds, (int) config('queryproxy.migrations.timeout', ExecutionTimeout::MIGRATION_DEFAULT));

        // A step whose run was asked to stop sends nothing, so it does not wait for the slot to be settled.
        if ($run->stop_requested_at === null && ! $this->slots->acquire($connection->id, $step->id, self::SLOT_LEASE_UNTIL_CLAIM)) {
            return false;
        }

        $claimed = false;

        try {
            $this->machine->startTarget($target, $run);

            $carried = $this->claim($step, $workerId, $timeout + self::LEASE_SLACK);
            $claimed = $carried !== null;

            if ($carried === null) {
                return true;
            }

            $this->process(new MigrationStepContext(
                step: $step,
                run: $run->refresh(),
                target: $target->refresh(),
                connection: $connection,
                migration: $step->migration,
                workerId: $workerId,
                timeout: $timeout,
                leaseSeconds: $timeout + self::LEASE_SLACK,
                startedAt: hrtime(true),
                carried: $carried,
            ));

            return true;
        } finally {
            // Only a slot nobody runs under: a copy that lost the claim must not free the winner's.
            if (! $claimed) {
                $this->slots->releaseIfIdle($step->id);
            }
        }
    }

    /**
     * Claim the step and, in the same transaction, give a step of a retry run
     * the statements an earlier attempt already put on the target. A claimed
     * step therefore always says what is there, however early it ends (a stop,
     * a refused check, a target that cannot be reached, a dead worker), and a
     * later retry resumes after it.
     *
     * @return int|null how many statements were carried over, null when the claim was lost
     *
     * @throws MigrationStepAbandoned
     */
    private function claim(MigrationStep $step, string $workerId, int $leaseSeconds): ?int
    {
        return $this->appWrite(fn () => DB::transaction(
            fn (): ?int => $this->machine->claimStep($step, $workerId, $leaseSeconds) ? MigrationResume::resume($step) : null,
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | One claimed step
    |--------------------------------------------------------------------------
    */

    private function process(MigrationStepContext $ctx): void
    {
        try {
            $this->markRunStarted($ctx);

            // A stop asked for before this migration began: nothing is sent, and no slot is needed for that.
            $stop = $this->requestedStop($ctx);

            if ($stop !== null) {
                $this->settleStopped($ctx, $stop, MigrationStepStatus::NotApplied, 'The run was stopped before this migration started; nothing was sent to the target.', clean: true);

                return;
            }

            if (! $this->slots->extend($ctx->connection->id, $ctx->step->id, $ctx->leaseSeconds)) {
                throw new MigrationPreflightFailed('The connection\'s migration slot was taken by another step before this one started; nothing was run.');
            }

            $plan = $this->prepare($ctx);
            $db = $this->openSession($ctx, $plan['txMode']);

            $this->runStatements($ctx, $plan['statements'], $plan['txMode'], $db);
        } catch (UnsupportedMigrationTarget $e) {
            // Nothing was sent, and the server says nothing about the migration: the target is not locked for it.
            $this->settleFailed($ctx, MigrationStepStatus::NotApplied, MigrationLockReason::Failed, $this->safeMessage($e, $ctx), leaveUnlocked: true);
        } catch (MigrationPreflightFailed $e) {
            $this->settleFailed($ctx, MigrationStepStatus::NotApplied, MigrationLockReason::Failed, $this->safeMessage($e, $ctx));
        } catch (MigrationStepAbandoned $e) {
            Log::warning('A migration step was abandoned; the reaper settles its outcome.', [
                'step_id' => $ctx->step->id,
                'run_id' => $ctx->run->id,
                'reason' => $e->getMessage(),
                'cause' => $e->getPrevious() ? $e->getPrevious()::class : null,
            ]);
        } catch (Throwable $e) {
            Log::error('A migration step failed unexpectedly.', [
                'step_id' => $ctx->step->id,
                'run_id' => $ctx->run->id,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            // Before the first statement nothing reached the target, so the outcome is known.
            if ($ctx->recordedStatements === 0) {
                $this->settleFailed($ctx, MigrationStepStatus::NotApplied, MigrationLockReason::Failed, $this->safeMessage($e, $ctx));
            }
        } finally {
            // Closing the session also rolls back a PostgreSQL transaction that was left open.
            $this->factory->purge($ctx->connection);
        }
    }

    private function markRunStarted(MigrationStepContext $ctx): void
    {
        if (! $this->machine->transitionRun($ctx->run, MigrationRunStatus::Queued, MigrationRunStatus::Running)) {
            return;
        }

        audit()->record(AuditEvent::MigrationRunStarted, team: $ctx->run->project->team, actor: $ctx->run->reviewer, connection: $ctx->connection, metadata: [
            'run_id' => $ctx->run->id,
            'project_id' => $ctx->run->project_id,
            'kind' => $ctx->run->kind->value,
            'steps' => $ctx->run->steps()->count(),
        ]);

        // Once per run (the transition above is conditional), and queued: chat
        // neither holds up nor fails the migration.
        $this->announce(fn () => ApprovalNotifier::runStarted($ctx->run));
    }

    /**
     * Checks that need no contact with the target. Any failure here means
     * nothing was sent: the step is not applied and the target is locked.
     *
     * @return array{statements: list<string>, txMode: MigrationTxMode}
     *
     * @throws MigrationPreflightFailed
     */
    private function prepare(MigrationStepContext $ctx): array
    {
        $migration = $ctx->migration;
        $driver = $ctx->connection->driver;

        if (! in_array($driver, [DbDriver::Pgsql, DbDriver::Mysql, DbDriver::Mariadb], true)) {
            throw new MigrationPreflightFailed("Migrations are not supported on {$driver->label()} targets.");
        }

        if ($migration->status !== ProjectMigrationStatus::Published) {
            throw new MigrationPreflightFailed('The migration is no longer published.');
        }

        $stepChecksum = $ctx->step->checksum;

        if (! MigrationChecksum::matches($migration) || $stepChecksum === null || ! hash_equals((string) $migration->checksum, $stepChecksum)) {
            throw new MigrationPreflightFailed('The migration\'s content no longer matches the checksum recorded when it was published; it is not run.');
        }

        $script = (string) ($ctx->isRollback() ? $migration->down_sql : $migration->up_sql);

        if (trim($script) === '') {
            throw new MigrationPreflightFailed('The migration has no script to run.');
        }

        $inLedger = $this->ledger->stepsQuery($ctx->target)->reorder()
            ->where('migration_steps.migration_id', $migration->id)
            ->exists();

        if ($ctx->isRollback() && ! $inLedger) {
            throw new MigrationPreflightFailed('The migration to roll back is not applied on this target.');
        }

        if ($ctx->isRollback() && $this->ledger->lastApplied($ctx->target)?->migration_id !== $migration->id) {
            throw new MigrationPreflightFailed('The migration to roll back is no longer the one applied last.');
        }

        if (! $ctx->isRollback() && $inLedger) {
            throw new MigrationPreflightFailed('The migration is already applied on this target.');
        }

        // The rules may have changed since publish: the guard reads the script again.
        $inspection = $this->inspector->inspectMigration($script, $driver);

        if (! $inspection->passes()) {
            throw new MigrationPreflightFailed('The SQL guard refuses the migration now: '.implode(' ', $inspection->violations));
        }

        if (! $ctx->isRollback() && $ctx->step->tx_mode !== null && $ctx->step->tx_mode !== $inspection->txMode) {
            throw new MigrationPreflightFailed('The guard classifies the migration differently than when it was published; it is not run.');
        }

        $statements = $inspection->preparedStatements();

        if ($statements === []) {
            throw new MigrationPreflightFailed('The migration has no executable statement.');
        }

        return ['statements' => $statements, 'txMode' => $inspection->txMode];
    }

    /**
     * A fresh session on the target, ready for the first statement: no
     * reconnecting, engine and sql_mode checked, session recorded for
     * cancelling, limits set and, for a PostgreSQL transaction, BEGIN sent and
     * the xid stored. No migration statement has been sent when this returns.
     *
     * @throws UnsupportedMigrationTarget when the server is not one migrations support
     * @throws MigrationPreflightFailed
     */
    private function openSession(MigrationStepContext $ctx, MigrationTxMode $txMode): DatabaseConnection
    {
        $driver = $ctx->connection->driver;
        $transactional = $txMode === MigrationTxMode::Transactional;

        // Nothing of an earlier migration's session (search_path, SET ...) may leak into this one.
        $this->factory->purge($ctx->connection);

        $db = DB::connection($this->factory->configure($ctx->connection));
        $db->getPdo();

        $db->setReconnector(function (): never {
            throw new LostConnectionException('The connection to the target was lost; the statement is not re-run on a new session.');
        });

        $serverVersionNum = 0;

        if ($driver === DbDriver::Pgsql) {
            $row = $db->selectOne("SELECT version() AS version, current_setting('server_version_num') AS num");
            $version = (string) ($row->version ?? '');
            $serverVersionNum = (int) ($row->num ?? 0);

            if (MigrationEngineProbe::isUnsupportedPgsql($version)) {
                throw new UnsupportedMigrationTarget(MigrationEngineProbe::UNSUPPORTED_MESSAGE);
            }

            if (! $this->session->enableClientConnectionCheck($db, $serverVersionNum)) {
                Log::info('The target does not let the migration session check its client connection; a dead worker is noticed by the reaper instead.', [
                    'connection_id' => $ctx->connection->id,
                ]);
            }
        }

        $this->session->assertMigrationSessionSafe($db, $driver);

        $this->recordBackendSession($ctx, $db, $driver);

        if (! $transactional) {
            $this->session->applyMigrationLimits($db, $driver, false, $ctx->timeout);

            return $db;
        }

        $db->beginTransaction();
        $this->session->applyMigrationLimits($db, $driver, true, $ctx->timeout);

        $xid = (string) $db->selectOne($serverVersionNum >= self::PG_XACT_ID_MIN_VERSION
            ? 'SELECT pg_current_xact_id()::text AS xid'
            : 'SELECT txid_current()::text AS xid')->xid;

        $this->appWrite(function () use ($ctx, $xid): void {
            $stored = MigrationStep::query()
                ->whereKey($ctx->step->id)
                ->where('status', MigrationStepStatus::Running->value)
                ->where('worker_id', $ctx->workerId)
                ->update(['pg_xid' => $xid, 'updated_at' => now()]);

            if ($stored === 0) {
                throw new MigrationStepAbandoned('The step is no longer claimed by this worker.');
            }
        });

        return $db;
    }

    /** Best effort: the id of the target session lets a stop or the reaper cancel what runs on it. */
    private function recordBackendSession(MigrationStepContext $ctx, DatabaseConnection $db, DbDriver $driver): void
    {
        $session = $this->canceller->identify($db, $driver);

        if ($session === null) {
            return;
        }

        try {
            MigrationStep::query()
                ->whereKey($ctx->step->id)
                ->where('status', MigrationStepStatus::Running->value)
                ->update(['backend_pid' => $session['pid'], 'backend_session' => $session['token']]);
        } catch (Throwable $e) {
            Log::warning('Could not record the target session of a running migration step.', [
                'step_id' => $ctx->step->id,
                'exception' => $e::class,
            ]);
        }
    }

    /**
     * Send the statements one by one, then settle the step. A statement that
     * fails settles the step as failed and ends the loop; what cannot be
     * settled is abandoned (MigrationStepAbandoned). The statements a retry
     * carried over from an earlier attempt are not sent again.
     *
     * @param  list<string>  $statements
     */
    private function runStatements(MigrationStepContext $ctx, array $statements, MigrationTxMode $txMode, DatabaseConnection $db): void
    {
        $transactional = $txMode === MigrationTxMode::Transactional;

        foreach ($statements as $index => $sql) {
            $ordinal = $index + 1;

            if ($ordinal <= $ctx->carried) {
                continue;
            }

            $execution = $this->recordIntent($ctx, $ordinal);
            $ctx->recordedStatements = $ordinal;

            // Read after the intent is committed: a stop asked for later finds the `started` record and signals
            // the statement, one asked for earlier is seen here and the statement is never sent.
            $stop = $this->requestedStop($ctx);

            if ($stop !== null) {
                $this->stopBeforeSending($ctx, $txMode, $db, $execution, $ordinal, $stop);

                return;
            }

            $startedAt = hrtime(true);

            try {
                $affected = $this->sendStatement($db, $ctx->connection->driver, $sql);
            } catch (Throwable $e) {
                $this->failOnStatement($ctx, $txMode, $db, $execution, $ordinal, $sql, $e);

                return;
            }

            $durationMs = intdiv(hrtime(true) - $startedAt, 1_000_000);

            $recorded = $this->appWrite(fn () => $this->machine->transitionStatement($execution, MigrationStatementStatus::Started, MigrationStatementStatus::Succeeded, [
                'affected_rows' => max(0, $affected),
                'duration_ms' => $durationMs,
            ]));

            if (! $recorded) {
                // The statement ran on the target, but the reaper had already settled it: say so, write nothing over it.
                $this->recordLateCompletion($ctx, 'statement_succeeded', ['statement' => $ordinal]);

                throw new MigrationStepAbandoned("The record of statement {$ordinal} was settled by someone else.");
            }

            $this->renewLease($ctx);
        }

        if ($transactional) {
            // No further statement follows the last one, so a stop asked for while it ran is read here.
            $stop = $this->requestedStop($ctx);

            if ($stop !== null) {
                $this->rollBackForStop($db);
                $this->settleStopped($ctx, $stop, MigrationStepStatus::NotApplied, 'The run was stopped before the transaction was committed; it was rolled back and the target is unchanged.', rolledBack: true, clean: true);

                return;
            }

            if (! $this->commit($ctx, $db)) {
                return;
            }
        }

        $this->settleApplied($ctx, $txMode, count($statements));
    }

    /**
     * Send one migration statement and return the number of rows it affected.
     *
     * The server-side prepare is the normal path: the server refuses a second
     * command in it, however it reads the text. But a migration carries no
     * parameters, and behind that prepare PDO takes a "?" outside a literal or
     * a comment for one, which breaks the jsonb operators of PostgreSQL. Only
     * such a statement may go as written (emulated prepare without bindings),
     * see isSentAsWritten(). MySQL and MariaDB have no "?" operator and always
     * prepare (PDO itself sends CREATE TRIGGER and the like as written).
     *
     * PDO reads the text on both paths: "??" outside a literal or a comment (a
     * dollar-quoted body counts as outside) arrives as "?", and a statement
     * with both a "?" and what PDO takes for a ":name" parameter (the slice
     * a[:2], for one) is not sent; it fails with HY093.
     */
    private function sendStatement(DatabaseConnection $db, DbDriver $driver, string $sql): int
    {
        if ($driver !== DbDriver::Pgsql || ! $this->isSentAsWritten($db, $sql)) {
            return $db->affectingStatement($sql);
        }

        $pdo = $db->getPdo();
        $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);

        try {
            return $db->affectingStatement($sql);
        } finally {
            $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
        }
    }

    /**
     * Sent as written, every command the server finds in the message runs. So
     * all of this has to hold: the statement cannot be prepared because of a
     * "?", its text is one statement, and the server says that right now it
     * reads text the way that check does. The server is asked last, directly
     * before the send.
     */
    private function isSentAsWritten(DatabaseConnection $db, string $sql): bool
    {
        return str_contains($sql, '?')
            && $this->readsAsParameter($db->getPdo(), $sql)
            && $this->isSinglePgsqlStatement($sql)
            && $this->sessionReadsUtf8Text($db);
    }

    /**
     * Whether PDO makes a parameter out of part of this text, asked of PDO so
     * that it is the reading of the PHP version at hand. Nothing is sent: the
     * server-side prepare happens at execute(). A position no text reaches can
     * be bound only when PDO found no parameter; otherwise the bind is refused.
     */
    private function readsAsParameter(PDO $pdo, string $sql): bool
    {
        try {
            return ! $pdo->prepare($sql, [PDO::ATTR_EMULATE_PREPARES => false])->bindValue(65535, null);
        } catch (PDOException) {
            return true;
        }
    }

    /**
     * Whether the server takes the next message as UTF-8 without converting it,
     * and a "\" in a plain string as itself. Any earlier statement may have
     * changed the session, in ways its text does not show, and under another
     * encoding some bytes turn into "\" on the server, so only the server can
     * answer. It is asked with SHOW, a command of its own: a function, operator
     * or cast could have been replaced by the target account, which would then
     * give the answer itself. A failed read throws and any other value answers
     * false; either way nothing is sent as written.
     */
    private function sessionReadsUtf8Text(DatabaseConnection $db): bool
    {
        return $db->scalar('SHOW client_encoding', [], false) === 'UTF8'
            && $db->scalar('SHOW server_encoding', [], false) === 'UTF8'
            && $db->scalar('SHOW standard_conforming_strings', [], false) === 'on';
    }

    /**
     * Whether PostgreSQL, reading UTF-8 (sessionReadsUtf8Text()), can only take
     * this text as one statement: it holds no ";" outside comments, strings,
     * quoted identifiers and dollar-quoted bodies, told apart the way
     * PostgreSQL does it. This does not rely on the guard's splitter, which
     * reads some of them differently. Where the reading is not certain the
     * answer is false.
     */
    private function isSinglePgsqlStatement(string $sql): bool
    {
        if (! str_contains($sql, ';')) {
            return true;
        }

        // The last branch takes whole words, so that neither the "$" of a name such as a$b$ opens a dollar
        // quote nor the last "e" of a name starts an E'...' string. A plain string is matched only without a
        // "\": what it means there depends on standard_conforming_strings.
        $code = preg_replace(<<<'REGEX'
            ~
                -- [^\r\n]*+
              | (?<comment> /\* (?: (?&comment) | (?! /\* | \*/ ) . )*+ \*/ )
              | [eE] ' (?: [^'\\]++ | \\. | '' )*+ '
              | ' [^'\\]*+ '
              | " [^"]*+ "
              | (?<quote> \$ (?: [A-Za-z_\x80-\xff] [A-Za-z0-9_\x80-\xff]*+ )? \$ ) .*? \k<quote>
              | [A-Za-z_\x80-\xff] [A-Za-z0-9_$\x80-\xff]*+
            ~sx
            REGEX, ' ', $sql);

        // A quote that is left opens a string that does not end, or a plain one with a "\".
        return $code !== null && strpbrk($code, ";'") === false;
    }

    /**
     * Commit the PostgreSQL transaction. The step goes to `committing` first, so a
     * COMMIT whose answer is lost can be settled from the stored xid.
     *
     * @return bool true when the transaction committed
     */
    private function commit(MigrationStepContext $ctx, DatabaseConnection $db): bool
    {
        // The lease is part of the condition: a step the reaper has fenced must not go on to send COMMIT.
        $moved = $this->appWrite(fn () => MigrationStep::query()
            ->whereKey($ctx->step->id)
            ->where('status', MigrationStepStatus::Running->value)
            ->where('worker_id', $ctx->workerId)
            ->where('lease_expires_at', '>', now())
            ->update(['status' => MigrationStepStatus::Committing->value, 'updated_at' => now()]));

        if ($moved === 0) {
            throw new MigrationStepAbandoned('The step is no longer claimed by this worker; the transaction is not committed.');
        }

        $ctx->step->refresh();

        try {
            $db->commit();

            return true;
        } catch (Throwable $e) {
            if ($this->isLostConnection($e)) {
                throw new MigrationStepAbandoned('The COMMIT was sent but not acknowledged.', previous: $e);
            }

            // The server answered: the transaction did not commit (a deferred constraint, for example).
            try {
                $db->rollBack();
            } catch (Throwable) {
                // The server has nothing left to roll back.
            }

            Log::warning('The COMMIT of a migration transaction was refused by the target.', [
                'step_id' => $ctx->step->id,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            $this->settleFailed($ctx, MigrationStepStatus::NotApplied, MigrationLockReason::Failed, $this->safeMessage($e, $ctx), rolledBack: true);

            return false;
        }
    }

    /**
     * Record the intent to run a statement. Never retried into a second send:
     * if the record turns out to exist already, the statement is not sent.
     *
     * @throws MigrationStepAbandoned
     */
    private function recordIntent(MigrationStepContext $ctx, int $ordinal): MigrationStatementExecution
    {
        try {
            return $this->appWrite(fn () => $this->machine->beginStatement($ctx->step, $ordinal, $ctx->workerId));
        } catch (InvalidMigrationTransition $e) {
            throw new MigrationStepAbandoned($e->getMessage(), previous: $e);
        }
    }

    /**
     * A statement failed on the target. What that means depends on the mode:
     *
     *  - transaction: everything is rolled back; the step is not applied. If the
     *    connection died instead, nobody can say whether the transaction ended
     *    in a rollback: the reaper reads it from the xid.
     *  - statement by statement: earlier statements stay applied (partial), or
     *    none ran (not applied). A dead connection leaves the statement unknown.
     */
    private function failOnStatement(MigrationStepContext $ctx, MigrationTxMode $txMode, DatabaseConnection $db, MigrationStatementExecution $execution, int $ordinal, string $sql, Throwable $e): void
    {
        $transactional = $txMode === MigrationTxMode::Transactional;
        $lost = $this->isLostConnection($e);

        if ($transactional && $lost) {
            throw new MigrationStepAbandoned("The connection to the target dropped during statement {$ordinal} of a transaction.", previous: $e);
        }

        if (! $lost && $this->cancelledByStop($ctx, $e)) {
            $this->stopOnCancelledStatement($ctx, $txMode, $db, $execution, $ordinal, $sql);

            return;
        }

        if ($transactional) {
            try {
                $db->rollBack();
            } catch (Throwable) {
                // The server has nothing left to roll back.
            }
        }

        Log::warning('A migration statement failed on the target.', [
            'step_id' => $ctx->step->id,
            'ordinal' => $ordinal,
            'exception' => $e::class,
            'message' => $e->getMessage(),
        ]);

        $message = $this->safeMessage($e, $ctx);

        if ($transactional) {
            $this->settleFailed($ctx, MigrationStepStatus::NotApplied, MigrationLockReason::Failed, $message, $execution, MigrationStatementStatus::Failed, rolledBack: true);

            return;
        }

        // CREATE INDEX CONCURRENTLY that fails late leaves an INVALID index behind: say so, a retry would meet it.
        if ($ctx->connection->driver === DbDriver::Pgsql && preg_match('/\bCONCURRENTLY\b/i', $sql) === 1) {
            $message .= ' A failed CONCURRENTLY statement can leave an INVALID index on the target; check for it and drop it before retrying.';
        }

        if ($lost) {
            $this->settleFailed($ctx, MigrationStepStatus::Unknown, MigrationLockReason::Unknown, $message, $execution, MigrationStatementStatus::Unknown);

            return;
        }

        $this->settleFailed(
            $ctx,
            $ordinal > 1 ? MigrationStepStatus::Partial : MigrationStepStatus::NotApplied,
            MigrationLockReason::Failed,
            $message,
            $execution,
            MigrationStatementStatus::Failed,
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Stop requests and resuming a retried migration
    |--------------------------------------------------------------------------
    */

    /** The stop the run was asked to make, read from the application database, or null when none was asked for. */
    private function requestedStop(MigrationStepContext $ctx): ?MigrationStopMode
    {
        return $this->appWrite(function () use ($ctx): ?MigrationStopMode {
            $run = MigrationRun::query()->whereKey($ctx->run->id)->first(['id', 'stop_requested_at', 'stop_mode']);

            if ($run === null || $run->stop_requested_at === null) {
                return null;
            }

            return $run->stop_mode ?? MigrationStopMode::AfterStatement;
        });
    }

    /**
     * A stop was asked for and the statement whose intent was just recorded was
     * not sent. PostgreSQL transaction: rolled back, the target is as it was.
     * Statement by statement: what ran before stays in place.
     */
    private function stopBeforeSending(MigrationStepContext $ctx, MigrationTxMode $txMode, DatabaseConnection $db, MigrationStatementExecution $execution, int $ordinal, MigrationStopMode $mode): void
    {
        if ($txMode === MigrationTxMode::Transactional) {
            $this->rollBackForStop($db);

            $this->settleStopped($ctx, $mode, MigrationStepStatus::NotApplied, $ordinal === 1
                ? 'The run was stopped before the first statement was sent; nothing was run on the target.'
                : "The run was stopped before statement {$ordinal}; the transaction was rolled back and the target is unchanged.",
                $execution, MigrationStatementStatus::Cancelled, rolledBack: true, clean: true);

            return;
        }

        if ($ordinal === 1) {
            $this->settleStopped($ctx, $mode, MigrationStepStatus::NotApplied, 'The run was stopped before the first statement was sent; nothing was run on the target.', $execution, MigrationStatementStatus::Cancelled, clean: true);

            return;
        }

        $done = $ordinal - 1;

        $this->settleStopped($ctx, $mode, MigrationStepStatus::Partial, "The run was stopped after statement {$done}; {$done} statement(s) took effect and the rest did not run.", $execution, MigrationStatementStatus::Cancelled);
    }

    /**
     * Roll the PostgreSQL transaction back because the run was asked to stop.
     *
     * @throws MigrationStepAbandoned when whether the transaction ended cannot be said; the reaper reads it from the xid
     */
    private function rollBackForStop(DatabaseConnection $db): void
    {
        try {
            $db->rollBack();
        } catch (Throwable $e) {
            throw new MigrationStepAbandoned('The transaction could not be rolled back after a stop request.', previous: $e);
        }
    }

    /** Whether the statement that just failed is the one a `kill` stop request cancelled on the target. */
    private function cancelledByStop(MigrationStepContext $ctx, Throwable $e): bool
    {
        if ($this->requestedStop($ctx) !== MigrationStopMode::Kill) {
            return false;
        }

        $driverError = $e instanceof QueryException ? $e->getPrevious() : $e;
        $info = $driverError instanceof PDOException && is_array($driverError->errorInfo) ? $driverError->errorInfo : [];

        return match ($ctx->connection->driver) {
            // query_canceled
            DbDriver::Pgsql => (string) ($info[0] ?? $e->getCode()) === '57014',
            // ER_QUERY_INTERRUPTED, from KILL QUERY
            default => (int) ($info[1] ?? 0) === 1317,
        };
    }

    /**
     * The target answered that the statement was cancelled, as a `kill` stop
     * asked. PostgreSQL transaction: a transaction that took that error cannot
     * commit, so the target is unchanged. A PostgreSQL statement outside one was
     * aborted by the server. A CONCURRENTLY statement is not undone by that (it
     * works in several transactions of its own and can leave an INVALID index),
     * so it is `unknown`. MySQL and MariaDB: whether a cancelled statement was
     * undone is not established (ADR-031), so it is `unknown` too.
     */
    private function stopOnCancelledStatement(MigrationStepContext $ctx, MigrationTxMode $txMode, DatabaseConnection $db, MigrationStatementExecution $execution, int $ordinal, string $sql): void
    {
        $mode = MigrationStopMode::Kill;

        if ($txMode === MigrationTxMode::Transactional) {
            try {
                $db->rollBack();
            } catch (Throwable) {
                // The server has nothing left to roll back; the transaction cannot commit anyway.
            }

            $this->settleStopped($ctx, $mode, MigrationStepStatus::NotApplied, "Statement {$ordinal} was cancelled on request; the transaction was rolled back and the target is unchanged.", $execution, MigrationStatementStatus::Cancelled, rolledBack: true, clean: true);

            return;
        }

        if ($ctx->connection->driver !== DbDriver::Pgsql) {
            $this->settleStopped($ctx, $mode, MigrationStepStatus::Unknown, "Statement {$ordinal} was cancelled on request; whether it took effect could not be established.", $execution, MigrationStatementStatus::Unknown);

            return;
        }

        if (preg_match('/\bCONCURRENTLY\b/i', $sql) === 1) {
            $this->settleStopped($ctx, $mode, MigrationStepStatus::Unknown, "Statement {$ordinal} was cancelled on request; a cancelled CONCURRENTLY statement is not undone as a whole and can leave an INVALID index on the target; check for it and drop it before retrying.", $execution, MigrationStatementStatus::Unknown);

            return;
        }

        $this->settleStopped(
            $ctx,
            $mode,
            $ordinal > 1 ? MigrationStepStatus::Partial : MigrationStepStatus::NotApplied,
            "Statement {$ordinal} was cancelled on request.",
            $execution,
            MigrationStatementStatus::Cancelled,
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Settling the outcome (application database)
    |--------------------------------------------------------------------------
    */

    /**
     * "Not applied" says the target is unchanged. A step of a retry run can only
     * say that when the attempts it retries left nothing there either: while an
     * earlier one is in doubt the outcome stays `unknown`
     * (MigrationResume::keepEarlierDoubt()), and with statements carried over it
     * is `partial`.
     *
     * @return array{0: MigrationStepStatus, 1: string} the outcome to record and its message
     *
     * @throws MigrationStepAbandoned
     */
    private function withEarlierAttempt(MigrationStepContext $ctx, MigrationStepStatus $outcome, string $message): array
    {
        [$outcome, $message] = $this->appWrite(fn (): array => MigrationResume::keepEarlierDoubt($ctx->step, $outcome, $message, $ctx->connection, $this->canceller));

        if ($outcome === MigrationStepStatus::NotApplied && $ctx->carried > 0) {
            return [MigrationStepStatus::Partial, $message." {$ctx->carried} statement(s) of an earlier attempt are already on the target."];
        }

        return [$outcome, $message];
    }

    /**
     * The step ended without taking full effect: record it, stop the run, lock
     * the target, free the slot, audit, and tell the people who must know. One
     * application-database transaction; if the step was already settled by
     * someone else (the reaper) nothing here is written.
     *
     * With $leaveUnlocked the target goes back to ready instead, unless this
     * run found it locked: a retry run that sends nothing leaves the target as
     * locked as the dba found it.
     */
    private function settleFailed(
        MigrationStepContext $ctx,
        MigrationStepStatus $outcome,
        MigrationLockReason $reason,
        string $message,
        ?MigrationStatementExecution $failed = null,
        MigrationStatementStatus $failedAs = MigrationStatementStatus::Failed,
        bool $rolledBack = false,
        bool $leaveUnlocked = false,
    ): void {
        try {
            [$outcome, $message] = $this->withEarlierAttempt($ctx, $outcome, $message);

            if ($outcome === MigrationStepStatus::Unknown && $reason === MigrationLockReason::Failed) {
                $reason = MigrationLockReason::Unknown;
            }

            // null: the step was settled by someone else; true: the target is locked; false: it is ready again.
            $locked = $this->appWrite(fn () => DB::transaction(function () use ($ctx, $outcome, $reason, $message, $failed, $failedAs, $rolledBack, $leaveUnlocked): ?bool {
                $step = $ctx->step;

                // A step that is committing can only end as applied, not applied or unknown.
                $from = array_values(array_filter(
                    [MigrationStepStatus::Running, MigrationStepStatus::Committing],
                    fn (MigrationStepStatus $status) => $status->canTransitionTo($outcome),
                ));

                if (! $this->machine->transitionStep($step, $from, $outcome, ['error_message' => $message])) {
                    return null;
                }

                if ($rolledBack) {
                    // Inside a transaction that was rolled back, "succeeded" proves nothing.
                    foreach (MigrationStatementExecution::query()->where('step_id', $step->id)->where('status', MigrationStatementStatus::Succeeded->value)->get() as $statement) {
                        $this->machine->transitionStatement($statement, MigrationStatementStatus::Succeeded, MigrationStatementStatus::RolledBack);
                    }
                }

                if ($failed !== null) {
                    $this->machine->transitionStatement($failed, MigrationStatementStatus::Started, $failedAs, ['error_message' => $message]);
                }

                // Queued as well: the run may not have been marked as started when the step failed.
                $this->machine->transitionRun($ctx->run, [MigrationRunStatus::Queued, MigrationRunStatus::Running], MigrationRunStatus::Failed);
                $keepsLock = ! $leaveUnlocked || MigrationResume::previousStep($step) !== null;

                if ($keepsLock) {
                    $this->machine->lockTarget($ctx->target, $ctx->run, $reason, $step);
                } else {
                    $this->machine->finishTarget($ctx->target, $ctx->run);
                }

                $this->slots->release($step->id);

                $applied = MigrationStatementExecution::query()
                    ->where('step_id', $step->id)
                    ->where('status', MigrationStatementStatus::Succeeded->value)
                    ->get()
                    ->count();

                $base = [
                    'run_id' => $ctx->run->id,
                    'project_id' => $ctx->run->project_id,
                    'step_id' => $step->id,
                ];

                audit()->record(AuditEvent::MigrationStepFailed, team: $ctx->run->project->team, actor: $ctx->run->reviewer, connection: $ctx->connection, metadata: [
                    ...$base,
                    'migration_id' => $step->migration_id,
                    'sequence' => $step->sequence,
                    'outcome' => $outcome->value,
                    'tx_mode' => $step->tx_mode?->value,
                    ...($failed !== null ? ['statement' => $failed->ordinal] : []),
                    'applied_statements' => $applied,
                    'error' => $message,
                ]);

                if ($keepsLock) {
                    audit()->record(AuditEvent::MigrationTargetLocked, team: $ctx->run->project->team, actor: $ctx->run->reviewer, connection: $ctx->connection, metadata: [
                        ...$base,
                        'reason' => $reason->value,
                    ]);
                }

                return $keepsLock;
            }));
        } catch (MigrationStepAbandoned $e) {
            Log::warning('The outcome of a failed migration step could not be written; the reaper settles it.', [
                'step_id' => $ctx->step->id,
                'cause' => $e->getPrevious() ? $e->getPrevious()::class : null,
            ]);

            return;
        }

        if ($locked === null) {
            Log::warning('A migration step was settled by someone else before this worker could record its failure.', ['step_id' => $ctx->step->id]);
            $this->recordLateCompletion($ctx, $outcome->value);

            return;
        }

        $this->announce(function () use ($ctx, $locked): void {
            $run = $ctx->run->fresh();

            if ($locked) {
                ApprovalNotifier::targetLocked($ctx->target->fresh(), $run);
            }

            ApprovalNotifier::runFinished($run);
        });
    }

    /**
     * The run ended because it was stopped. In one application-database
     * transaction: the step and its statements are recorded, the run is
     * `stopped`, the slot is freed and the target either goes back to ready
     * (the stop provably left nothing behind) or is locked until a dba
     * resolves it. The only target that goes back to ready is one this run
     * did not find locked: a retry run that is stopped on the migration it
     * retries leaves the target as locked as the dba found it.
     */
    private function settleStopped(
        MigrationStepContext $ctx,
        MigrationStopMode $mode,
        MigrationStepStatus $outcome,
        string $message,
        ?MigrationStatementExecution $affected = null,
        MigrationStatementStatus $affectedAs = MigrationStatementStatus::Cancelled,
        bool $rolledBack = false,
        bool $clean = false,
    ): void {
        try {
            [$outcome, $message] = $this->withEarlierAttempt($ctx, $outcome, $message);
            $message = $this->errors->sanitize($message, $ctx->connection);

            // null: the step was settled by someone else; true: the target is locked; false: it is ready again.
            $locked = $this->appWrite(fn () => DB::transaction(function () use ($ctx, $mode, $outcome, $message, $affected, $affectedAs, $rolledBack, $clean): ?bool {
                $step = $ctx->step;

                $from = array_values(array_filter(
                    [MigrationStepStatus::Running, MigrationStepStatus::Committing],
                    fn (MigrationStepStatus $status) => $status->canTransitionTo($outcome),
                ));

                if (! $this->machine->transitionStep($step, $from, $outcome, ['error_message' => $message])) {
                    return null;
                }

                if ($rolledBack) {
                    foreach (MigrationStatementExecution::query()->where('step_id', $step->id)->where('status', MigrationStatementStatus::Succeeded->value)->get() as $statement) {
                        $this->machine->transitionStatement($statement, MigrationStatementStatus::Succeeded, MigrationStatementStatus::RolledBack);
                    }
                }

                if ($affected !== null) {
                    $this->machine->transitionStatement($affected, MigrationStatementStatus::Started, $affectedAs, ['error_message' => $message]);
                }

                $this->machine->transitionRun($ctx->run, MigrationRunStatus::Running, MigrationRunStatus::Stopped);

                $keepsLock = ! $clean || MigrationResume::previousStep($step) !== null;

                if ($keepsLock) {
                    $this->machine->lockTarget($ctx->target, $ctx->run, MigrationLockReason::Cancelled, $step);
                } else {
                    $this->machine->finishTarget($ctx->target, $ctx->run);
                }

                $this->slots->release($step->id);

                $applied = MigrationStatementExecution::query()
                    ->where('step_id', $step->id)
                    ->where('status', MigrationStatementStatus::Succeeded->value)
                    ->get()
                    ->count();

                $base = [
                    'run_id' => $ctx->run->id,
                    'project_id' => $ctx->run->project_id,
                    'step_id' => $step->id,
                ];

                $team = $ctx->run->project->team;
                $stopper = $ctx->run->fresh()?->stopRequester;

                audit()->record(AuditEvent::MigrationRunStopped, team: $team, actor: $stopper, connection: $ctx->connection, metadata: [
                    ...$base,
                    'migration_id' => $step->migration_id,
                    'sequence' => $step->sequence,
                    'mode' => $mode->value,
                    'outcome' => $outcome->value,
                    'applied_statements' => $applied,
                    'target' => $keepsLock ? 'locked' : 'ready',
                    'error' => $message,
                ]);

                if ($keepsLock) {
                    audit()->record(AuditEvent::MigrationTargetLocked, team: $team, actor: $stopper, connection: $ctx->connection, metadata: [
                        ...$base,
                        'reason' => MigrationLockReason::Cancelled->value,
                    ]);
                }

                return $keepsLock;
            }));
        } catch (MigrationStepAbandoned $e) {
            Log::warning('The outcome of a stopped migration step could not be written; the reaper settles it.', [
                'step_id' => $ctx->step->id,
                'cause' => $e->getPrevious() ? $e->getPrevious()::class : null,
            ]);

            return;
        }

        if ($locked === null) {
            Log::warning('A migration step was settled by someone else before this worker could record its stop.', ['step_id' => $ctx->step->id]);
            $this->recordLateCompletion($ctx, $outcome->value);

            return;
        }

        $this->announce(function () use ($ctx, $locked): void {
            $run = $ctx->run->fresh();

            if ($locked) {
                ApprovalNotifier::targetLocked($ctx->target->fresh(), $run);
            }

            ApprovalNotifier::runFinished($run);
        });
    }

    /**
     * The step took full effect. In one application-database transaction: it is
     * recorded as applied (in the ledger; a rollback takes the migration out of
     * it), the slot is freed, and either the next step is dispatched or the run
     * ends and the target is ready again. A dispatch that fails undoes all of it.
     */
    private function settleApplied(MigrationStepContext $ctx, MigrationTxMode $txMode, int $statementCount): void
    {
        try {
            $finished = $this->appWrite(fn () => DB::transaction(function () use ($ctx, $txMode, $statementCount): ?bool {
                $step = $ctx->step;

                if (! $this->machine->transitionStep($step, [MigrationStepStatus::Running, MigrationStepStatus::Committing], MigrationStepStatus::Applied)) {
                    return null;
                }

                if ($ctx->isRollback()) {
                    $taken = $this->ledger->stepsQuery($ctx->target)->reorder()
                        ->where('migration_steps.migration_id', $step->migration_id)
                        ->first();

                    if ($taken === null || ! $this->machine->markRolledBack($taken)) {
                        Log::warning('The migration a rollback took back was not found in the ledger.', ['step_id' => $step->id]);
                    }
                }

                $next = MigrationStep::query()
                    ->where('run_id', $ctx->run->id)
                    ->where('status', MigrationStepStatus::Pending->value)
                    ->orderBy('sequence')
                    ->first();

                $this->slots->release($step->id);

                if ($next !== null) {
                    $this->dispatcher->dispatchStep($next);
                } else {
                    $this->machine->transitionRun($ctx->run, MigrationRunStatus::Running, MigrationRunStatus::Succeeded);
                    $this->machine->finishTarget($ctx->target, $ctx->run);
                }

                audit()->record(AuditEvent::MigrationStepApplied, team: $ctx->run->project->team, actor: $ctx->run->reviewer, connection: $ctx->connection, metadata: [
                    'run_id' => $ctx->run->id,
                    'project_id' => $ctx->run->project_id,
                    'step_id' => $step->id,
                    'migration_id' => $step->migration_id,
                    'sequence' => $step->sequence,
                    'kind' => $ctx->run->kind->value,
                    'tx_mode' => $txMode->value,
                    'statements' => $statementCount,
                    'duration_ms' => $ctx->elapsedMs(),
                    'run_finished' => $next === null,
                ]);

                return $next === null;
            }));
        } catch (MigrationStepAbandoned $e) {
            Log::warning('The outcome of an applied migration step could not be written; the reaper settles it.', [
                'step_id' => $ctx->step->id,
                'cause' => $e->getPrevious() ? $e->getPrevious()::class : null,
            ]);

            return;
        }

        if ($finished === null) {
            Log::warning('A migration step was settled by someone else before this worker could record it as applied.', ['step_id' => $ctx->step->id]);
            $this->recordLateCompletion($ctx, MigrationStepStatus::Applied->value);

            return;
        }

        if ($finished) {
            $this->announce(fn () => ApprovalNotifier::runFinished($ctx->run->fresh()));
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    /**
     * A write to the application database that follows work on the target. It is
     * an idempotent update, not a second execution, so it may be repeated a few
     * times; when the database stays unreachable the step is abandoned.
     *
     * @template T
     *
     * @param  callable(): T  $write
     * @return T
     *
     * @throws MigrationStepAbandoned
     */
    private function appWrite(callable $write): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $write();
            } catch (QueryException|PDOException $e) {
                if ($attempt >= self::APP_WRITE_ATTEMPTS) {
                    throw new MigrationStepAbandoned('The application database could not be written.', previous: $e);
                }

                usleep(self::APP_WRITE_PAUSE_MICROSECONDS);
            }
        }
    }

    /**
     * Between statements the step shows it is alive and renews its lease and
     * the slot's. A renewed lease reaches no further than the first one did:
     * the job's process is ended at its timeout (ApplyMigrationStep), so a
     * lease counted again from the last statement would only keep the reaper
     * and the connection waiting for a worker that is gone. Never less than the
     * slack, for a worker without that deadline.
     */
    private function renewLease(MigrationStepContext $ctx): void
    {
        $leaseSeconds = max(self::LEASE_SLACK, $ctx->leaseSeconds - intdiv(hrtime(true) - $ctx->startedAt, 1_000_000_000));

        $this->appWrite(function () use ($ctx, $leaseSeconds): void {
            // A lease that ran out is not pushed forward again: once the reaper fenced the step, only it decides.
            $renewed = MigrationStep::query()
                ->whereKey($ctx->step->id)
                ->where('worker_id', $ctx->workerId)
                ->whereIn('status', [MigrationStepStatus::Running->value, MigrationStepStatus::Committing->value])
                ->where('lease_expires_at', '>', now())
                ->update([
                    'heartbeat_at' => now(),
                    'lease_expires_at' => now()->addSeconds($leaseSeconds),
                    'updated_at' => now(),
                ]);

            if ($renewed === 0 && ! $this->holdsLease($ctx)) {
                throw new MigrationStepAbandoned('The step\'s lease ran out or it was settled by someone else; nothing more is sent.');
            }

            // A slot that is no longer this step's means another migration may be running on the connection: send nothing more.
            if (! $this->slots->extend($ctx->connection->id, $ctx->step->id, $leaseSeconds)) {
                throw new MigrationStepAbandoned('The connection\'s migration slot is no longer held by this step.');
            }
        });
    }

    /** MySQL reports changed rows, not matched ones: an update that changed nothing still means the step is ours. */
    private function holdsLease(MigrationStepContext $ctx): bool
    {
        return MigrationStep::query()
            ->whereKey($ctx->step->id)
            ->where('worker_id', $ctx->workerId)
            ->whereIn('status', [MigrationStepStatus::Running->value, MigrationStepStatus::Committing->value])
            ->where('lease_expires_at', '>', now())
            ->get()
            ->isNotEmpty();
    }

    private function isLostConnection(Throwable $e): bool
    {
        return $e instanceof LostConnectionException || $this->lostConnections->causedByLostConnection($e);
    }

    /** Redacted and masked, or the fixed message when that cannot be done (ADR-014). */
    private function safeMessage(Throwable|string $error, MigrationStepContext $ctx): string
    {
        return $this->errors->sanitize($error, $ctx->connection);
    }

    /**
     * This worker got a result for a step the reaper had already settled (ADR-031):
     * the settled record stands, and the late result goes to the audit trail so a
     * DBA can compare the two. Never fails the worker.
     *
     * @param  array<string, mixed>  $extra
     */
    private function recordLateCompletion(MigrationStepContext $ctx, string $workerOutcome, array $extra = []): void
    {
        try {
            $step = $ctx->step->fresh();

            audit()->record(AuditEvent::MigrationLateCompletion, team: $ctx->run->project->team, connection: $ctx->connection, metadata: [
                'run_id' => $ctx->run->id,
                'project_id' => $ctx->run->project_id,
                'step_id' => $ctx->step->id,
                'migration_id' => $ctx->step->migration_id,
                'sequence' => $ctx->step->sequence,
                'worker_outcome' => $workerOutcome,
                'recorded_outcome' => $step?->status->value,
                ...$extra,
            ], system: true);
        } catch (Throwable $e) {
            Log::error('Recording a late migration completion failed.', ['step_id' => $ctx->step->id, 'exception' => $e::class]);
        }
    }

    /** Notifications never undo or fail an outcome that is already written. */
    private function announce(callable $notify): void
    {
        try {
            $notify();
        } catch (Throwable $e) {
            Log::error('Notifying about a migration run failed.', ['exception' => $e::class]);
        }
    }
}
