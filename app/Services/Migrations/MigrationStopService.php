<?php

namespace App\Services\Migrations;

use App\Enums\AuditEvent;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStatementStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationStopMode;
use App\Models\MigrationRun;
use App\Models\MigrationStatementExecution;
use App\Models\MigrationStep;
use App\Models\User;
use App\Services\Execution\BackendCanceller;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Asking a queued or running migration run to stop (ADR-031, K-5).
 *
 * This only records the request, on the run, and, for `kill`, signals the
 * statement that runs on the target. The run is not stopped here: the worker
 * reads the request when a step starts, before every statement and before the
 * COMMIT of a PostgreSQL transaction, settles the step it is on and ends the
 * run as `stopped`
 * (MigrationExecutor::settleStopped). Whether the target goes back to ready or
 * is locked is decided there, from what the target is known to hold.
 *
 *  - after_statement: the statement that runs is left to finish; none follows.
 *  - kill: the same, and the running statement is cancelled on the target
 *    (pg_cancel_backend, KILL QUERY).
 *
 * A second request may only make the first one stronger (after_statement to
 * kill), with one exception: while a statement still runs, `kill` may be asked
 * for again, which sends the signal again (the first one may not have reached
 * the target). The request is a conditional UPDATE, so two people stopping the
 * same run cannot both win, and it is audited in the same transaction; what
 * became of the signal is audited after it.
 *
 * The cancel signal can reach a session between two statements, where it does
 * nothing, if it is sent while the worker is about to send the statement. The
 * worker records the statement as started before it sends it and reads the
 * request after that; so as long as the statement is recorded as started and
 * the step still runs, the signal is repeated a couple of times.
 *
 * The request is committed before the first signal, so it stands whatever the
 * target does. BackendCanceller gives up on a target that does not answer, and
 * a target that slow is not asked again: the call returns and says that the
 * signal did not get through.
 */
class MigrationStopService
{
    /** How often the cancel signal is sent while the statement is still recorded as running, and the pause between sends. */
    private const SIGNAL_ATTEMPTS = 3;

    private const SIGNAL_PAUSE_MICROSECONDS = 300_000;

    /** Seconds after which the signal is not sent again: a target that makes the sends take this long is not answering. */
    private const SIGNAL_BUDGET_SECONDS = 5;

    public function __construct(private readonly BackendCanceller $canceller) {}

    /**
     * @throws AuthorizationException when the user may not stop the run
     * @throws ValidationException when the run is not queued or running, or a stop at least as strong was already asked for
     */
    public function request(MigrationRun $run, User $user, MigrationStopMode $mode): MigrationStopResult
    {
        Gate::forUser($user)->authorize('stop', $run);

        DB::transaction(fn () => $this->record($run, $user, $mode));

        $run->refresh();

        $signalled = $mode === MigrationStopMode::Kill ? $this->cancelRunningStatement($run) : null;

        if ($signalled !== null) {
            audit()->record(AuditEvent::MigrationRunStopSignalled, team: $run->project->team, actor: $user, connection: $run->connection, metadata: [
                'run_id' => $run->id,
                'project_id' => $run->project_id,
                'signalled' => $signalled,
            ]);
        }

        return new MigrationStopResult($run, $signalled);
    }

    /**
     * Write the request on the run and audit it.
     *
     * @throws ValidationException
     */
    private function record(MigrationRun $run, User $user, MigrationStopMode $mode): void
    {
        $open = fn (): Builder => MigrationRun::query()
            ->whereKey($run->id)
            ->whereIn('status', [MigrationRunStatus::Queued->value, MigrationRunStatus::Running->value]);

        $request = [
            'stop_requested_at' => now(),
            'stop_mode' => $mode->value,
            'stop_requested_by' => $user->id,
            'updated_at' => now(),
        ];

        $kill = $mode === MigrationStopMode::Kill;
        $extra = [];

        if ($open()->whereNull('stop_mode')->update($request) === 0) {
            if ($kill && $open()->where('stop_mode', MigrationStopMode::AfterStatement->value)->update($request) > 0) {
                $extra = ['escalated' => true];
            } elseif ($kill && $this->killCanBeRepeated($run)) {
                // The request stands as it was made; only the signal is sent again.
                $extra = ['repeated' => true];
            } else {
                $run->refresh();

                throw ValidationException::withMessages([
                    'stop' => in_array($run->status, [MigrationRunStatus::Queued, MigrationRunStatus::Running], true)
                        ? 'A stop was already requested for this run.'
                        : 'Only a queued or running migration run can be stopped.',
                ]);
            }
        }

        audit()->record(AuditEvent::MigrationRunStopRequested, team: $run->project->team, actor: $user, connection: $run->connection, metadata: [
            'run_id' => $run->id,
            'project_id' => $run->project_id,
            'mode' => $mode->value,
            ...$extra,
        ]);
    }

    /** A `kill` was already asked for and a statement of the run still runs. */
    private function killCanBeRepeated(MigrationRun $run): bool
    {
        $asked = MigrationRun::query()
            ->whereKey($run->id)
            ->where('status', MigrationRunStatus::Running->value)
            ->where('stop_mode', MigrationStopMode::Kill->value)
            ->exists();

        $step = $asked ? $this->runningStep($run) : null;

        return $step !== null && $this->statementIsRunning($step);
    }

    /**
     * Cancel the statement the run's active step has recorded as started, on
     * the target session the step recorded.
     *
     * @return bool|null whether the target accepted the signal; null when no statement was running
     */
    private function cancelRunningStatement(MigrationRun $run): ?bool
    {
        $connection = $run->connection;
        $signalled = null;
        $startedAt = hrtime(true);

        for ($attempt = 1; $attempt <= self::SIGNAL_ATTEMPTS; $attempt++) {
            $step = $this->runningStep($run);

            if ($connection === null || $step === null || $step->backend_pid === null || ! $this->statementIsRunning($step)) {
                return $signalled;
            }

            $signalled = $this->canceller->cancel($connection, $step->backend_pid, $step->backend_session) || $signalled === true;

            if (hrtime(true) - $startedAt >= self::SIGNAL_BUDGET_SECONDS * 1_000_000_000) {
                return $signalled;
            }

            usleep(self::SIGNAL_PAUSE_MICROSECONDS);
        }

        return $signalled;
    }

    /** A step that is committing is left alone: a COMMIT that is on its way is not cancelled. */
    private function runningStep(MigrationRun $run): ?MigrationStep
    {
        return MigrationStep::query()
            ->where('run_id', $run->id)
            ->where('status', MigrationStepStatus::Running->value)
            ->orderBy('sequence')
            ->first();
    }

    private function statementIsRunning(MigrationStep $step): bool
    {
        return MigrationStatementExecution::query()
            ->where('step_id', $step->id)
            ->where('status', MigrationStatementStatus::Started->value)
            ->get()
            ->isNotEmpty();
    }
}
