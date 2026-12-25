<?php

namespace App\Livewire\Migrations;

use App\Enums\DbDriver;
use App\Enums\MigrationRunKind;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationTxMode;
use App\Models\MigrationRun;
use App\Models\MigrationStep;
use App\Models\ProjectMigration;
use App\Services\Approvals\DecisionRules;
use App\Services\Approvals\MigrationRunApprovalService;
use App\Services\Migrations\MigrationResume;
use App\Services\Sql\SqlInspector;
use App\Services\Sql\SqlRedactor;
use App\Support\ExecutionTimeout;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The review screen of a run (ADR-010, ADR-031): the scripts it covers, how
 * they run and their time limits, and the decision. An override is approved
 * with a written reason in the same form, so this is also where a chat
 * "Approve" that would be an override lands (route `migrations.runs.override`,
 * outside the role groups: the run policy decides who may review).
 *
 * The scripts carry literal values: who may not write migrations reads them
 * redacted.
 */
#[Title('Review migration run')]
class RunReview extends Component
{
    public MigrationRun $run;

    /** The reason of an override approval. */
    public string $reason = '';

    public string $rejectionReason = '';

    #[Locked]
    public bool $showRejectForm = false;

    #[Locked]
    public ?string $notice = null;

    /** Livewire updates do not pass through the route's flag middleware, so each request re-checks it. */
    public function boot(): void
    {
        abort_unless(config('queryproxy.migrations.enabled'), 404);
    }

    public function mount(MigrationRun $run): void
    {
        $this->run = $run;
        $this->authorize('view', $run);
    }

    /**
     * The migrations a run covers: those of its steps once it was approved,
     * and until then the published ones of its range, which is what an
     * approval turns into steps.
     *
     * @return Collection<int, ProjectMigration>
     */
    public static function migrationsOf(MigrationRun $run): Collection
    {
        $stepped = $run->steps()->pluck('migration_id');

        return ProjectMigration::query()
            ->where('project_id', $run->project_id)
            ->when(
                $stepped->isNotEmpty(),
                fn ($query) => $query->whereIn('id', $stepped),
                fn ($query) => $query
                    ->whereBetween('sequence', [$run->from_sequence, $run->to_sequence])
                    ->when($run->status === MigrationRunStatus::Pending, fn ($query) => $query->published()),
            )
            ->orderBy('sequence')
            ->get();
    }

    public function approve(MigrationRunApprovalService $approvals): void
    {
        if (! $this->stillPending()) {
            return;
        }

        $reason = $approvals->isOverride($this->run, auth()->user()) ? $this->reason : null;

        if (! $this->decide(fn () => $approvals->approve($this->run, auth()->user(), 'web', $reason))) {
            return;
        }

        session()->flash('run-status', "Run #{$this->run->id} is approved and queued.");
        $this->redirectRoute('migrations.runs.show', ['run' => $this->run->id], navigate: false);
    }

    public function startReject(): void
    {
        $this->resetValidation();
        $this->showRejectForm = true;
    }

    public function closeReject(): void
    {
        $this->resetValidation();
        $this->showRejectForm = false;
    }

    public function reject(MigrationRunApprovalService $approvals): void
    {
        $this->validate([
            'rejectionReason' => ['required', 'string', 'max:'.DecisionRules::MAX_REASON_LENGTH],
        ], attributes: ['rejectionReason' => 'rejection reason']);

        if (! $this->stillPending()) {
            return;
        }

        if (! $this->decide(fn () => $approvals->reject($this->run, auth()->user(), $this->rejectionReason))) {
            return;
        }

        $this->showRejectForm = false;
        $this->notice = "Run #{$this->run->id} is rejected.";
    }

    public function cancel(MigrationRunApprovalService $approvals): void
    {
        if (! $this->stillPending()) {
            return;
        }

        if ($this->decide(fn () => $approvals->cancel($this->run, auth()->user()))) {
            $this->notice = 'The request is cancelled; the target can take a new run.';
        }
    }

    public function render(MigrationRunApprovalService $approvals)
    {
        // Membership can end while a tab is open; mount's check is not enough.
        $this->authorize('view', $this->run);

        $run = $this->run->refresh()->load(['project.team', 'connection', 'requester', 'reviewer']);
        $user = auth()->user();
        $pending = $run->status === MigrationRunStatus::Pending;
        $canReview = $pending && Gate::allows('review', $run);

        return view('livewire.migrations.run-review', [
            ...self::describe($run),
            'run' => $run,
            'pending' => $pending,
            'canReview' => $canReview,
            'isOverride' => $canReview && $approvals->isOverride($run, $user),
            'canCancel' => $pending && Gate::allows('cancel', $run),
            'isOwn' => $run->requested_by === $user->id,
        ]);
    }

    /**
     * What a reviewer has to see of a run before deciding it (PRD 3.11): both
     * scripts of every migration, how they run, their time limits and, for a
     * retry, where it starts. One description serves the review screen and the
     * approval queue (view `livewire.migrations.partials.run-scripts`).
     *
     * @return array{items: \Illuminate\Support\Collection<int, array{migration: ProjectMigration, txMode: ?MigrationTxMode, timeout: int, up: ?string, down: ?string, hasDown: bool}>, canViewRaw: bool, rollback: bool, lockTimeout: int, resume: ?array{sequence: int, from: int}}
     */
    public static function describe(MigrationRun $run): array
    {
        $inspector = app(SqlInspector::class);
        $redactor = app(SqlRedactor::class);
        $driver = $run->connection->driver;
        $rollback = $run->kind === MigrationRunKind::Rollback;
        $ceiling = (int) config('queryproxy.migrations.timeout', ExecutionTimeout::MIGRATION_DEFAULT);
        $canViewRaw = null;

        $items = self::migrationsOf($run)->toBase()->map(function (ProjectMigration $migration) use ($driver, $rollback, $ceiling, $inspector, $redactor, $run, &$canViewRaw) {
            // The rule is per project, so one answer serves every migration of the run.
            $canViewRaw ??= Gate::allows('viewRawSql', $migration->setRelation('project', $run->project));

            $shown = fn (?string $sql) => $sql === null || $canViewRaw ? $sql : $redactor->redact($sql, $driver);

            return [
                'migration' => $migration,
                // A down script stores no transaction mode: it is read the way the executor reads it.
                'txMode' => $rollback ? self::txModeOf((string) $migration->down_sql, $driver, $inspector) : $migration->tx_mode,
                'timeout' => ExecutionTimeout::forMigration($migration->timeout_seconds, $ceiling),
                'up' => $shown($migration->up_sql),
                'down' => $shown($migration->down_sql),
                'hasDown' => $migration->down_sql !== null,
            ];
        });

        return [
            'items' => $items,
            'canViewRaw' => (bool) $canViewRaw,
            'rollback' => $rollback,
            'lockTimeout' => (int) config('queryproxy.migrations.lock_timeout'),
            'resume' => self::resume($run),
        ];
    }

    /** A run decided while the page was open is a message, not a "not allowed" page. */
    private function stillPending(): bool
    {
        // An error of an earlier try must not outlive it: the services add their own again.
        $this->resetValidation();
        $this->notice = null;
        $this->run->refresh();

        if ($this->run->status !== MigrationRunStatus::Pending) {
            $this->notice = 'This run has already been decided.';

            return false;
        }

        return true;
    }

    /**
     * @param  callable(): void  $decision
     * @return bool false when somebody else decided first
     *
     * @throws AuthorizationException when the user may not decide a run that is still pending
     */
    private function decide(callable $decision): bool
    {
        try {
            $decision();
        } catch (AuthorizationException $e) {
            $this->run->refresh();

            if ($this->run->status === MigrationRunStatus::Pending) {
                throw $e;
            }

            $this->notice = 'This run has already been decided.';

            return false;
        }

        $this->run->refresh();

        return true;
    }

    private static function txModeOf(string $script, DbDriver $driver, SqlInspector $inspector): ?MigrationTxMode
    {
        if (trim($script) === '') {
            return null;
        }

        try {
            return $inspector->inspectMigration($script, $driver)->txMode;
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Where a retry picks the interrupted migration up again (K-4).
     *
     * @return array{sequence: int, from: int}|null null when this is no retry
     */
    private static function resume(MigrationRun $run): ?array
    {
        if ($run->retry_of_run_id === null) {
            return null;
        }

        $previous = MigrationStep::query()
            ->where('run_id', $run->retry_of_run_id)
            ->where('sequence', $run->from_sequence)
            ->first();

        return $previous === null
            ? null
            : ['sequence' => $previous->sequence, 'from' => MigrationResume::resumablePrefix($previous) + 1];
    }
}
