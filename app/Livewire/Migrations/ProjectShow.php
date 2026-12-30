<?php

namespace App\Livewire\Migrations;

use App\Enums\DbDriver;
use App\Enums\MigrationTargetState;
use App\Models\Connection;
use App\Models\MigrationProject;
use App\Models\MigrationRun;
use App\Models\MigrationTarget;
use App\Models\ProjectMigration;
use App\Models\Team;
use App\Services\Migrations\MigrationBaselineService;
use App\Services\Migrations\MigrationLedger;
use App\Services\Migrations\MigrationProjectService;
use App\Services\Migrations\MigrationRunService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * One project: its migrations with their status, its targets with the summary
 * of each target's ledger, and (for a dba) adding and removing targets and the
 * baseline of a target that has nothing applied yet (ADR-031). Per target an
 * apply or a rollback run is requested by whoever may request one.
 */
#[Title('Migration project')]
class ProjectShow extends Component
{
    use WithPagination;

    public MigrationProject $project;

    /** The connection chosen in the add-target form. */
    public string $connectionId = '';

    public ?int $baselineTargetId = null;

    public string $baselineThrough = '';

    public string $baselineNote = '';

    /** The target whose apply form is open. */
    #[Locked]
    public ?int $applyTargetId = null;

    /** The last migration of the requested range. */
    public string $applyThrough = '';

    /** The target whose rollback form is open. */
    #[Locked]
    public ?int $rollbackTargetId = null;

    /** The migration the rollback form names; a request for another one is not sent unseen. */
    #[Locked]
    public ?int $rollbackSequence = null;

    /** The requester's note on the apply or rollback run. */
    public string $runNote = '';

    /** Result of the last target action, shown above the targets. */
    public ?string $notice = null;

    /** Livewire updates do not pass through the route's flag middleware, so each request re-checks it. */
    public function boot(): void
    {
        abort_unless(config('queryproxy.migrations.enabled'), 404);
    }

    public function mount(MigrationProject $project): void
    {
        abort_unless($project->team_id === $this->team()->id, 404);

        $this->project = $project;
        $this->authorize('view', $project);
    }

    private function team(): Team
    {
        return auth()->user()->currentTeam() ?? abort(403);
    }

    public function addTarget(MigrationProjectService $projects): void
    {
        $this->authorize('manageTargets', $this->project);
        $this->notice = null;

        $connection = ctype_digit($this->connectionId)
            ? Connection::forTeam($this->team())->find((int) $this->connectionId)
            : null;

        if ($connection === null) {
            throw ValidationException::withMessages(['connection' => 'Choose a connection to add.']);
        }

        $projects->addTarget($this->project, $connection, auth()->user());

        $this->connectionId = '';
        $this->notice = "{$connection->name} is now a target of this project.";
    }

    public function removeTarget(int $targetId, MigrationProjectService $projects): void
    {
        $target = $this->project->targets()->with('connection')->findOrFail($targetId);

        $this->authorize('manageTargets', $this->project);
        $this->notice = null;

        $projects->removeTarget($target, auth()->user());

        $this->baselineTargetId = $this->baselineTargetId === $targetId ? null : $this->baselineTargetId;
        $this->notice = "{$target->connection->name} was removed from this project.";
    }

    public function openBaseline(int $targetId, MigrationBaselineService $baselines): void
    {
        $target = $this->project->targets()->findOrFail($targetId);

        $this->authorize('baseline', $this->project);
        $this->notice = null;
        $this->resetValidation();

        if (! $baselines->isPossible($target)) {
            throw ValidationException::withMessages(['target' => 'A baseline is possible only on a ready target with an empty ledger.']);
        }

        $this->baselineTargetId = $targetId;
        $this->baselineThrough = '';
        $this->baselineNote = '';
    }

    public function closeBaseline(): void
    {
        $this->resetValidation();
        $this->baselineTargetId = null;
    }

    public function baseline(MigrationBaselineService $baselines): void
    {
        $target = $this->project->targets()->with('connection')->findOrFail($this->baselineTargetId ?? 0);

        $this->authorize('baseline', $this->project);

        if (! ctype_digit($this->baselineThrough)) {
            throw ValidationException::withMessages(['sequence' => 'Choose the last migration to mark as applied.']);
        }

        $through = (int) $this->baselineThrough;
        $baselines->baseline($target, $through, auth()->user(), $this->baselineNote);

        $this->baselineTargetId = null;
        $this->notice = "{$target->connection->name}: migrations up to #{$through} are marked as applied.";
    }

    public function openApply(int $targetId, MigrationLedger $ledger): void
    {
        $target = $this->requestableTarget($targetId);
        $pending = $ledger->pending($target);

        if ($pending->isEmpty()) {
            throw ValidationException::withMessages(['migration' => 'Nothing is pending on this target: every published migration is applied.']);
        }

        $this->closeRunForm();
        $this->applyTargetId = $targetId;
        $this->applyThrough = (string) $pending->last()->sequence;
    }

    public function openRollback(int $targetId, MigrationLedger $ledger): void
    {
        $target = $this->requestableTarget($targetId);
        $this->closeRunForm();
        $this->rollbackTargetId = $targetId;
        $this->rollbackSequence = $ledger->lastApplied($target)?->sequence;
    }

    public function closeRunForm(): void
    {
        $this->resetValidation();
        $this->reset('applyTargetId', 'applyThrough', 'rollbackTargetId', 'rollbackSequence', 'runNote');
    }

    public function requestApply(MigrationRunService $runs): void
    {
        $target = $this->requestableTarget($this->applyTargetId ?? 0);

        if (! ctype_digit($this->applyThrough)) {
            throw ValidationException::withMessages(['sequence' => 'Choose the last migration to apply.']);
        }

        $this->openedRun($runs->requestApply($target, auth()->user(), (int) $this->applyThrough, $this->runNote));
    }

    public function requestRollback(MigrationRunService $runs, MigrationLedger $ledger): void
    {
        $target = $this->requestableTarget($this->rollbackTargetId ?? 0);
        $lastApplied = $ledger->lastApplied($target)?->sequence;

        // Another run may have finished while the form was open: the form is shown again for what is last now.
        if ($lastApplied !== $this->rollbackSequence) {
            $this->rollbackSequence = $lastApplied;
            $this->runNote = '';

            throw ValidationException::withMessages(['migration' => 'The migration applied last on this target changed; look at it again before you request the rollback.']);
        }

        $this->openedRun($runs->requestRollback($target, auth()->user(), $this->runNote));
    }

    private function requestableTarget(int $targetId): MigrationTarget
    {
        $target = $this->project->targets()->findOrFail($targetId);

        $this->authorize('request', [MigrationRun::class, $target]);
        $this->resetValidation();
        $this->notice = null;

        return $target;
    }

    private function openedRun(MigrationRun $run): void
    {
        session()->flash('run-status', "Run #{$run->id} is waiting for a DBA's approval.");
        $this->redirectRoute('migrations.runs.show', ['run' => $run->id], navigate: false);
    }

    public function render(MigrationLedger $ledger, MigrationBaselineService $baselines)
    {
        // Membership can end while a tab is open; mount's check is not enough.
        $this->authorize('view', $this->project);

        $project = $this->project;
        $canManage = Gate::allows('manageTargets', $project);

        $targets = $project->targets()->with('connection')->get()
            ->sortBy(fn (MigrationTarget $target) => $target->connection->name)
            ->values();

        $canResolve = false;

        $targetRows = $targets->map(function (MigrationTarget $target) use ($ledger, $baselines, $project, $canManage, &$canResolve) {
            $target->setRelation('project', $project);

            $lastApplied = $ledger->lastApplied($target);
            $pending = $ledger->pending($target);
            $canRequest = Gate::allows('request', [MigrationRun::class, $target]);
            $canResolve = $canResolve || Gate::allows('resolve', [MigrationRun::class, $target]);
            $free = $target->state === MigrationTargetState::Ready && $target->active_run_id === null;

            return [
                'target' => $target,
                'applied' => $ledger->stepsQuery($target)->reorder()->count(),
                'lastApplied' => $lastApplied?->sequence,
                'pending' => $pending->count(),
                'canBaseline' => $canManage && $baselines->isPossible($target),
                'canApply' => $canRequest && $free && $pending->isNotEmpty(),
                'canRollback' => $canRequest && $free && $lastApplied !== null
                    && $project->migrations()->whereKey($lastApplied->migration_id)->whereNotNull('down_sql')->where('down_sql', '<>', '')->exists(),
                'choices' => $this->applyTargetId === $target->id ? $pending : collect(),
                'latestRun' => $project->runs()->where('connection_id', $target->connection_id)->latest('id')->first(['id', 'status', 'kind']),
            ];
        });

        $candidates = $canManage
            ? Connection::forTeam($this->team())
                ->whereIn('driver', [DbDriver::Pgsql->value, DbDriver::Mysql->value, DbDriver::Mariadb->value])
                ->whereNotIn('id', $targets->pluck('connection_id'))
                ->orderBy('name')
                ->get(['id', 'name', 'driver'])
            : collect();

        // The scripts are left out of the list: they can be a megabyte each.
        $migrations = $project->migrations()
            ->select(['id', 'project_id', 'sequence', 'title', 'status', 'tx_mode', 'created_by', 'published_at', 'updated_at'])
            ->with('creator')
            ->orderByRaw('(sequence is null) desc')
            ->orderByDesc('sequence')
            ->orderByDesc('id')
            ->paginate(25);

        $baselineChoices = $this->baselineTargetId === null
            ? collect()
            : $project->migrations()->published()->orderBy('sequence')->get(['id', 'sequence', 'title']);

        return view('livewire.migrations.project-show', [
            'targetRows' => $targetRows,
            'candidates' => $candidates,
            'migrations' => $migrations,
            'baselineChoices' => $baselineChoices,
            'canManage' => $canManage,
            'canResolve' => $canResolve,
            'running' => $targets->contains(fn (MigrationTarget $target) => $target->state === MigrationTargetState::Running),
            'canWrite' => Gate::allows('create', [ProjectMigration::class, $project]),
            'hasTargets' => $targets->isNotEmpty(),
        ]);
    }
}
