<?php

namespace App\Livewire\Migrations;

use App\Enums\ProjectMigrationStatus;
use App\Models\MigrationProject;
use App\Models\ProjectMigration;
use App\Models\Team;
use App\Services\Migrations\MigrationAuthoringService;
use App\Services\Migrations\MigrationProjectService;
use App\Services\Sql\SqlRedactor;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * One migration, read-only (ADR-031). Whoever may see the project sees it; the
 * scripts carry literal values, so only those who write migrations see them
 * as written. The auditor gets them with the literals replaced by `?`, or no
 * SQL at all when they cannot be redacted with confidence.
 */
#[Title('Migration')]
class MigrationShow extends Component
{
    public MigrationProject $project;

    public ProjectMigration $migration;

    public ?string $notice = null;

    /** @var list<int> the locked targets the withdraw button said it would unlock */
    #[Locked]
    public array $shownTargetIds = [];

    /** Livewire updates do not pass through the route's flag middleware, so each request re-checks it. */
    public function boot(): void
    {
        abort_unless(config('queryproxy.migrations.enabled'), 404);
    }

    public function mount(MigrationProject $project, ProjectMigration $migration): void
    {
        // Both come from the address, bound by id: the pair must belong together and to this team.
        abort_unless($project->team_id === $this->team()->id && $migration->project_id === $project->id, 404);

        $this->project = $project;
        $this->migration = $migration;
        $this->authorize('view', $migration);
    }

    private function team(): Team
    {
        return auth()->user()->currentTeam() ?? abort(403);
    }

    public function withdraw(MigrationAuthoringService $authoring): void
    {
        $this->notice = null;

        $unlocked = $authoring->unlockedByWithdrawal($this->migration->refresh(), auth()->user())->pluck('connection.name');

        $this->migration = $authoring->withdraw($this->migration, auth()->user(), $this->shownTargetIds);

        $this->notice = "Migration #{$this->migration->sequence} is withdrawn. Its number is not reused.".
            ($unlocked->isEmpty() ? '' : " Unlocked: {$unlocked->implode(', ')}.");
    }

    public function render(SqlRedactor $redactor, MigrationProjectService $projects, MigrationAuthoringService $authoring)
    {
        // Membership can end while a tab is open; mount's check is not enough.
        $this->authorize('view', $this->migration);

        $migration = $this->migration->refresh();
        $canViewRaw = Gate::allows('viewRawSql', $migration);
        $unlocks = $authoring->unlockedByWithdrawal($migration, auth()->user());
        $this->shownTargetIds = $unlocks->modelKeys();

        // The scripts are judged for the project's targets, so they decide the redactor's dialect.
        $driver = $projects->targetDrivers($this->project)[0] ?? null;

        return view('livewire.migrations.migration-show', [
            'migration' => $migration,
            'canViewRaw' => $canViewRaw,
            'canWrite' => Gate::allows('update', $migration),
            // Raw text never reaches the view for a reader who may not see it.
            'upSql' => $canViewRaw ? $migration->up_sql : $redactor->redact($migration->up_sql, $driver),
            'downSql' => $migration->down_sql === null
                ? null
                : ($canViewRaw ? $migration->down_sql : $redactor->redact($migration->down_sql, $driver)),
            'canWithdraw' => $migration->status === ProjectMigrationStatus::Published && Gate::allows('withdraw', $migration),
            'unlocks' => $unlocks->pluck('connection.name'),
        ]);
    }
}
