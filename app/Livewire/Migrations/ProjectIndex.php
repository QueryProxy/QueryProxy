<?php

namespace App\Livewire\Migrations;

use App\Enums\MigrationTargetState;
use App\Enums\ProjectMigrationStatus;
use App\Models\MigrationProject;
use App\Models\Team;
use App\Services\Migrations\MigrationProjectService;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The team's migration projects, and the form that creates one (ADR-031).
 * Every member of the team sees the list; only a dba creates.
 */
#[Title('Migrations')]
class ProjectIndex extends Component
{
    use WithPagination;

    public bool $showForm = false;

    public string $name = '';

    public string $description = '';

    /** Livewire updates do not pass through the route's flag middleware, so each request re-checks it. */
    public function boot(): void
    {
        abort_unless(config('queryproxy.migrations.enabled'), 404);
    }

    private function team(): Team
    {
        return auth()->user()->currentTeam() ?? abort(403);
    }

    public function openForm(): void
    {
        $this->authorize('create', [MigrationProject::class, $this->team()]);

        $this->resetValidation();
        $this->reset(['name', 'description']);
        $this->showForm = true;
    }

    public function closeForm(): void
    {
        $this->resetValidation();
        $this->showForm = false;
    }

    public function create(MigrationProjectService $projects): void
    {
        $project = $projects->create(
            $this->team(),
            auth()->user(),
            $this->name,
            trim($this->description) === '' ? null : $this->description,
        );

        $this->redirectRoute('migrations.projects.show', ['project' => $project->id]);
    }

    public function render()
    {
        $team = $this->team();
        $this->authorize('viewAny', [MigrationProject::class, $team]);

        $projects = MigrationProject::forTeam($team)
            ->withCount([
                'targets',
                'targets as locked_targets_count' => fn ($query) => $query->where('state', MigrationTargetState::Locked->value),
                'migrations as published_count' => fn ($query) => $query->where('status', ProjectMigrationStatus::Published->value),
                'migrations as drafts_count' => fn ($query) => $query->where('status', ProjectMigrationStatus::Draft->value),
            ])
            ->orderBy('name')
            ->paginate(20);

        return view('livewire.migrations.project-index', [
            'projects' => $projects,
            'canCreate' => Gate::allows('create', [MigrationProject::class, $team]),
        ]);
    }
}
