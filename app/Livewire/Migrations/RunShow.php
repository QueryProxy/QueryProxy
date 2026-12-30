<?php

namespace App\Livewire\Migrations;

use App\Enums\DbDriver;
use App\Enums\MigrationRunKind;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStatementStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationStopMode;
use App\Enums\MigrationTargetState;
use App\Enums\MigrationTxMode;
use App\Models\MigrationRun;
use App\Models\MigrationStatementExecution;
use App\Models\MigrationStep;
use App\Services\Approvals\MigrationRunApprovalService;
use App\Services\Migrations\MigrationResume;
use App\Services\Migrations\MigrationStopService;
use App\Services\Sql\SqlInspector;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * One migration run and its progress (ADR-031). Everything shown is read from
 * the application database; the target is never queried. No script is shown
 * here, and the error messages were redacted and masked before they were
 * stored, so every role of the team reads the same page.
 *
 * Like the request page, it is opened by whoever may see the run, whichever
 * team is current: notifications link here.
 */
#[Title('Migration run')]
class RunShow extends Component
{
    /** How many statements of one migration are listed; earlier ones are only counted. */
    private const LISTED_STATEMENTS = 100;

    public MigrationRun $run;

    #[Locked]
    public bool $confirmingStop = false;

    #[Locked]
    public ?string $notice = null;

    #[Locked]
    public ?string $warning = null;

    /** The status of the run a message was written for; the message goes when the run moves on. */
    #[Locked]
    public ?string $messageStatus = null;

    /**
     * Statement count and transaction mode of a step's script, by step id, so
     * a poll does not read the script again (a published script never changes).
     *
     * @var array<int, array{total: ?int, txMode: ?string}>
     */
    #[Locked]
    public array $scriptFacts = [];

    /** Livewire updates do not pass through the route's flag middleware, so each request re-checks it. */
    public function boot(): void
    {
        abort_unless(config('queryproxy.migrations.enabled'), 404);
    }

    public function mount(MigrationRun $run): void
    {
        $this->run = $run;
        $this->authorize('view', $run);
        // Kept in the component: a flash would be gone after the first poll.
        $this->notice = session('run-status');
        $this->messageStatus = $run->status->value;
    }

    public function openStop(): void
    {
        $this->authorize('stop', $this->run);
        $this->resetValidation();
        $this->confirmingStop = true;
    }

    public function closeStop(): void
    {
        $this->resetValidation();
        $this->confirmingStop = false;
    }

    public function stop(string $mode, MigrationStopService $stops): void
    {
        $mode = MigrationStopMode::tryFrom($mode) ?? abort(422);

        $this->resetValidation();
        $this->notice = $this->warning = null;
        $this->run->refresh();

        // A run that ended while the page was open is a message, not a "not allowed" page.
        if (! $this->isStoppable()) {
            $this->endedMeanwhile();

            return;
        }

        try {
            $result = $stops->request($this->run, auth()->user(), $mode);
        } catch (AuthorizationException $e) {
            $this->run->refresh();

            if ($this->isStoppable()) {
                throw $e;
            }

            $this->endedMeanwhile();

            return;
        }

        $this->run->refresh();
        $this->confirmingStop = false;
        $this->messageStatus = $this->run->status->value;

        if ($result->signalFailed()) {
            $this->warning = 'The stop is recorded, but the cancel signal did not reach the database. While the statement runs you can send it again with “Cancel the running statement”.';

            return;
        }

        $this->notice = match (true) {
            $mode === MigrationStopMode::AfterStatement => 'Stop requested. The run stops after the statement that runs now.',
            $result->signalled === true => 'Stop requested and the cancel signal was sent to the database.',
            default => 'Stop requested. No statement was running at that moment, so no cancel signal was sent.',
        };
    }

    public function cancel(MigrationRunApprovalService $approvals): void
    {
        $this->notice = $this->warning = null;
        $this->run->refresh();

        if ($this->run->status !== MigrationRunStatus::Pending) {
            $this->say('This run has already been decided.');

            return;
        }

        try {
            $approvals->cancel($this->run, auth()->user());
        } catch (AuthorizationException $e) {
            $this->run->refresh();

            if ($this->run->status === MigrationRunStatus::Pending) {
                throw $e;
            }

            $this->say('This run has already been decided.');

            return;
        }

        $this->run->refresh();
        $this->say('The request is cancelled; the target can take a new run.');
    }

    private function say(string $message): void
    {
        $this->notice = $message;
        $this->messageStatus = $this->run->status->value;
    }

    /** A duration for people: "850 ms", "12.4 s", "3m 05s", "2h 10m". */
    public static function duration(?int $milliseconds): string
    {
        if ($milliseconds === null) {
            return '—';
        }

        if ($milliseconds < 1000) {
            return $milliseconds.' ms';
        }

        if ($milliseconds < 60_000) {
            return number_format($milliseconds / 1000, 1).' s';
        }

        $seconds = intdiv($milliseconds, 1000);

        return $seconds < 3600
            ? sprintf('%dm %02ds', intdiv($seconds, 60), $seconds % 60)
            : sprintf('%dh %02dm', intdiv($seconds, 3600), intdiv($seconds % 3600, 60));
    }

    /** Milliseconds from $start to $end, or to now while it has not ended. */
    public static function elapsed(?CarbonInterface $start, ?CarbonInterface $end): ?int
    {
        return $start === null ? null : max(0, (int) $start->diffInMilliseconds($end ?? now()));
    }

    public function render(SqlInspector $inspector)
    {
        // Membership can end while a tab is open; mount's check is not enough.
        $this->authorize('view', $this->run);

        $run = $this->run->refresh()->load(['project.team', 'connection', 'requester', 'reviewer', 'stopRequester']);
        if ($this->messageStatus !== $run->status->value) {
            $this->notice = $this->warning = null;
        }

        $steps = $run->steps()->with('migration:id,project_id,sequence,title')->get();
        $counts = $this->statementCounts($steps);

        $open = $run->isOpen();
        $current = $this->currentStep($steps, $open);
        $facts = $current === null ? null : $this->scriptFacts($run, $current, $inspector);
        $currentCounts = $current === null ? null : $counts->get($current->id);
        $applied = $steps->filter(fn (MigrationStep $step) => $step->status->isInLedger())->count();

        $statements = $current === null
            ? collect()
            : MigrationStatementExecution::query()
                ->where('step_id', $current->id)
                ->orderByDesc('ordinal')
                ->limit(self::LISTED_STATEMENTS)
                ->get()
                ->reverse()
                ->values();

        $target = $run->target();
        $statementRunning = $statements->contains(fn (MigrationStatementExecution $statement) => $statement->status === MigrationStatementStatus::Started);

        $canStop = $this->isStoppable() && Gate::allows('stop', $run);
        $canKill = $canStop && $run->status === MigrationRunStatus::Running
            && ($run->stop_mode !== MigrationStopMode::Kill || $statementRunning);
        $canStopAfter = $canStop && $run->stop_mode === null;

        return view('livewire.migrations.run-show', [
            'run' => $run,
            'steps' => $steps,
            'counts' => $counts,
            'current' => $current,
            'statementTotal' => $facts['total'] ?? null,
            'statementOrdinal' => (int) ($currentCounts->last_ordinal ?? 0),
            'statements' => $statements,
            'unlisted' => max(0, (int) ($currentCounts->last_ordinal ?? 0) - $statements->count()),
            // Steps exist from the approval on; until then the run is only its range.
            'migrations' => $steps->isEmpty() ? RunReview::migrationsOf($run) : collect(),
            'applied' => $applied,
            'position' => $current === null ? $applied : $steps->search(fn (MigrationStep $step) => $step->id === $current->id) + 1,
            'affectedRows' => (int) $counts->sum('affected'),
            'open' => $open,
            'polling' => in_array($run->status, [MigrationRunStatus::Approved, MigrationRunStatus::Queued, MigrationRunStatus::Running], true),
            'canReview' => $run->status === MigrationRunStatus::Pending && Gate::allows('review', $run),
            'canCancel' => $run->status === MigrationRunStatus::Pending && Gate::allows('cancel', $run),
            'canStopAfter' => $canStopAfter,
            'canKill' => $canKill,
            'stopEffects' => $canStop && $this->confirmingStop
                ? $this->stopEffects($run, $current, $facts['txMode'] ?? null, (int) ($currentCounts->succeeded ?? 0))
                : null,
            'lockedHere' => $target !== null && $target->state === MigrationTargetState::Locked
                && $steps->contains('id', $target->locked_step_id),
            'target' => $target,
            'inCurrentTeam' => $run->project->team_id === auth()->user()->currentTeam()?->id,
        ]);
    }

    private function isStoppable(): bool
    {
        return in_array($this->run->status, [MigrationRunStatus::Queued, MigrationRunStatus::Running], true);
    }

    private function endedMeanwhile(): void
    {
        $this->confirmingStop = false;
        $this->say('This run is no longer queued or running.');
    }

    /**
     * Per step: the last statement recorded, how many succeeded and the rows those affected.
     *
     * @param  Collection<int, MigrationStep>  $steps
     * @return \Illuminate\Support\Collection<int, object{step_id: int, last_ordinal: int, succeeded: int, affected: int}>
     */
    private function statementCounts(Collection $steps): \Illuminate\Support\Collection
    {
        $succeeded = MigrationStatementStatus::Succeeded->value;

        return MigrationStatementExecution::query()
            ->whereIn('step_id', $steps->modelKeys())
            ->select('step_id')
            ->selectRaw('max(ordinal) as last_ordinal')
            ->selectRaw('sum(case when status = ? then 1 else 0 end) as succeeded', [$succeeded])
            ->selectRaw('sum(case when status = ? then coalesce(affected_rows, 0) else 0 end) as affected', [$succeeded])
            ->groupBy('step_id')
            ->toBase()
            ->get()
            ->keyBy('step_id');
    }

    /**
     * The migration the page is about: the one that runs or comes next while
     * the run is open, the one it ended on afterwards.
     *
     * @param  Collection<int, MigrationStep>  $steps
     */
    private function currentStep(Collection $steps, bool $open): ?MigrationStep
    {
        if ($open) {
            return $steps->first(fn (MigrationStep $step) => in_array($step->status, [MigrationStepStatus::Running, MigrationStepStatus::Committing], true))
                ?? $steps->first(fn (MigrationStep $step) => $step->status === MigrationStepStatus::Pending);
        }

        return $steps->first(fn (MigrationStep $step) => $step->status->locksTarget())
            ?? $steps->last(fn (MigrationStep $step) => $step->status !== MigrationStepStatus::Pending);
    }

    /**
     * How many statements the step's script has and how it runs, read the way
     * the executor reads it. A rollback step stores no transaction mode.
     *
     * @return array{total: ?int, txMode: ?string}
     */
    private function scriptFacts(MigrationRun $run, MigrationStep $step, SqlInspector $inspector): array
    {
        if (isset($this->scriptFacts[$step->id])) {
            return $this->scriptFacts[$step->id];
        }

        $script = (string) $step->migration()->value($run->kind === MigrationRunKind::Rollback ? 'down_sql' : 'up_sql');
        $total = null;
        $txMode = $step->tx_mode;

        if ($run->kind !== MigrationRunKind::Baseline && trim($script) !== '') {
            try {
                $inspection = $inspector->inspectMigration($script, $run->connection->driver);
                $total = count($inspection->preparedStatements()) ?: null;
                $txMode ??= $inspection->txMode;
            } catch (InvalidArgumentException) {
                // A script the guard can no longer read: the count is left unknown.
            }
        }

        return $this->scriptFacts[$step->id] = ['total' => $total, 'txMode' => $txMode?->value];
    }

    /**
     * What each way of stopping leaves behind on this engine (ADR-031, K-5),
     * as the executor settles it.
     *
     * @return array{after_statement: string, kill: string}
     */
    private function stopEffects(MigrationRun $run, ?MigrationStep $current, ?string $txMode, int $done): array
    {
        // As the executor decides it: a clean stop keeps the lock only on a migration that an
        // earlier attempt left unfinished, not on the later migrations of a retry run.
        $ready = $current === null || MigrationResume::previousStep($current) === null
            ? 'the target stays ready'
            : 'the target stays locked, because this migration was left unfinished by the run that is retried';
        $earlier = 'Migrations this run has already applied stay applied.';

        if ($current === null || $current->status === MigrationStepStatus::Pending) {
            $text = "No statement of the next migration has been sent. Stopping now sends none, and {$ready}. {$earlier}";

            return ['after_statement' => $text, 'kill' => $text];
        }

        if ($run->connection->driver !== DbDriver::Pgsql) {
            return [
                'after_statement' => "The statement that runs now finishes and no further one is sent. Each statement commits on its own: the statements that ran ({$done} so far, and the running one) stay applied and the target is locked until a DBA resolves it. If the running statement is the last one of its migration, that migration counts as applied. {$earlier}",
                'kill' => "The running statement is cancelled. The {$done} statement(s) that ran before it stay applied. Whether the cancelled statement took effect cannot be established: it is recorded as unknown and the target is locked until a DBA resolves it. {$earlier}",
            ];
        }

        if ($txMode === MigrationTxMode::NonTransactional->value) {
            return [
                'after_statement' => "The statement that runs now finishes. It runs outside a transaction, so what it does stays; no further migration starts. {$earlier}",
                'kill' => "The running statement is cancelled. It runs outside a transaction, so nothing is rolled back for you and the target is locked until a DBA resolves it. A cancelled CREATE INDEX CONCURRENTLY can leave an INVALID index that has to be dropped by hand. {$earlier}",
            ];
        }

        $rolledBack = "Nothing of this migration stays on the database and {$ready}. A migration that is already committing finishes. {$earlier}";

        return [
            'after_statement' => "The statement that runs now finishes, then the transaction of this migration is rolled back. {$rolledBack}",
            'kill' => "The running statement is cancelled and the transaction of this migration is rolled back. {$rolledBack}",
        ];
    }
}
