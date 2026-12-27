<?php

namespace App\Livewire\Migrations;

use App\Enums\MigrationRunKind;
use App\Enums\MigrationStepStatus;
use App\Models\MigrationProject;
use App\Models\MigrationRun;
use App\Models\MigrationStatementExecution;
use App\Models\MigrationTarget;
use App\Models\Team;
use App\Services\Migrations\MigrationAuthoringService;
use App\Services\Migrations\MigrationLedger;
use App\Services\Migrations\MigrationResolutionService;
use App\Services\Migrations\MigrationResume;
use App\Services\Migrations\MigrationRunService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * A locked target and the ways a dba lifts the lock (ADR-031, K-4): mark as
 * applied, unlock a migration that was proven applied, request a retry, or
 * withdraw a migration that was not applied (on the migration's page).
 * Everyone who may see the project reads why it is locked; the actions are
 * checked again by the services.
 */
#[Title('Locked target')]
class TargetResolve extends Component
{
    /** How many statements of the locking migration are listed. */
    private const LISTED_STATEMENTS = 100;

    public MigrationProject $project;

    public MigrationTarget $target;

    /**
     * The step the page showed when it was opened. A lock that changed since
     * must be looked at again before it is resolved.
     */
    #[Locked]
    public ?int $shownStepId = null;

    public string $markNote = '';

    public string $retryThrough = '';

    public string $retryNote = '';

    #[Locked]
    public ?string $notice = null;

    /** Livewire updates do not pass through the route's flag middleware, so each request re-checks it. */
    public function boot(): void
    {
        abort_unless(config('queryproxy.migrations.enabled'), 404);
    }

    public function mount(MigrationProject $project, MigrationTarget $target): void
    {
        abort_unless($project->team_id === $this->team()->id && $target->project_id === $project->id, 404);

        $this->project = $project;
        $this->target = $target;
        $this->authorize('view', $project);

        $step = $target->isLocked() ? $target->lockedStep : null;
        $this->shownStepId = $step?->id;
        $this->retryThrough = $step === null ? '' : (string) $step->run->to_sequence;
    }

    private function team(): Team
    {
        return auth()->user()->currentTeam() ?? abort(403);
    }

    public function markApplied(MigrationResolutionService $resolutions): void
    {
        $this->authorizeResolve();

        $step = $resolutions->markApplied($this->target, auth()->user(), $this->markNote);

        $this->markNote = '';
        $this->notice = "Migration #{$step->sequence} is marked as applied and the target is unlocked.";
    }

    public function unlock(MigrationResolutionService $resolutions): void
    {
        $this->authorizeResolve();

        $step = $resolutions->unlockProvenApplied($this->target, auth()->user());

        $this->notice = "The target is unlocked; migration #{$step->sequence} stays applied.";
    }

    public function retry(MigrationRunService $runs): void
    {
        $this->authorizeResolve();

        $run = $runs->requestRetry(
            $this->target,
            auth()->user(),
            ctype_digit($this->retryThrough) ? (int) $this->retryThrough : null,
            $this->retryNote,
        );

        session()->flash('run-status', "Retry run #{$run->id} is waiting for a DBA's approval.");
        $this->redirectRoute('migrations.runs.show', ['run' => $run->id], navigate: false);
    }

    /**
     * Permission first, then: the lock being resolved is the one that was shown.
     *
     * @throws ValidationException
     */
    private function authorizeResolve(): void
    {
        $this->authorize('resolve', [MigrationRun::class, $this->target]);
        $this->resetValidation();
        $this->notice = null;
        $this->target->refresh();

        if ($this->target->locked_step_id !== $this->shownStepId) {
            $this->shownStepId = $this->target->locked_step_id;

            throw ValidationException::withMessages(['target' => 'The lock of this target changed; look at it again before you resolve it.']);
        }
    }

    public function render(MigrationLedger $ledger, MigrationAuthoringService $authoring, MigrationRunService $runs)
    {
        // Membership can end while a tab is open; mount's check is not enough.
        $this->authorize('view', $this->project);

        $target = $this->target->refresh()->load('connection');
        $step = $target->isLocked() ? $target->lockedStep()->with(['run', 'migration:id,project_id,sequence,title,status'])->first() : null;
        $held = $target->active_run_id !== null;
        $canResolve = Gate::allows('resolve', [MigrationRun::class, $target]);
        $applied = $step?->status === MigrationStepStatus::Applied;
        $canRetry = $step !== null && ! $applied && $step->run->kind !== MigrationRunKind::Baseline;

        // Every locked target the withdrawal would unlock, this one included; empty when it is not a way out here.
        $withdrawUnlocks = $step?->migration === null
            ? collect()
            : $authoring->unlockedByWithdrawal($step->migration, auth()->user());

        $retryChoices = $canRetry && $canResolve && ! $held && $step->run->kind === MigrationRunKind::Apply
            ? $ledger->pending($target)->where('sequence', '>=', $step->sequence)->values()
            : collect();

        // The migration the selection names may have been withdrawn since, the interrupted run's last one included.
        if ($retryChoices->isNotEmpty() && ! $retryChoices->contains('sequence', (int) $this->retryThrough)) {
            $this->retryThrough = (string) $runs->retryEnd($target, $step->run);
        }

        $statements = $step === null
            ? collect()
            : MigrationStatementExecution::query()
                ->where('step_id', $step->id)
                ->orderByDesc('ordinal')
                ->limit(self::LISTED_STATEMENTS)
                ->get()
                ->reverse()
                ->values();

        return view('livewire.migrations.target-resolve', [
            'target' => $target,
            'step' => $step,
            'statements' => $statements,
            'canResolve' => $canResolve,
            'heldRunId' => $held ? $target->active_run_id : null,
            'applied' => $applied,
            'canRetry' => $canRetry,
            'canWithdraw' => $withdrawUnlocks->contains('id', $target->id),
            'otherUnlocks' => $withdrawUnlocks->where('id', '!=', $target->id)->pluck('connection.name'),
            'retryChoices' => $retryChoices,
            'resumeAt' => $canRetry ? MigrationResume::resumablePrefix($step) + 1 : null,
        ]);
    }
}
