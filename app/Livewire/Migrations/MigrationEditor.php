<?php

namespace App\Livewire\Migrations;

use App\Enums\DbDriver;
use App\Models\MigrationProject;
use App\Models\ProjectMigration;
use App\Models\Team;
use App\Services\Migrations\MigrationAuthoringService;
use App\Services\Migrations\MigrationProjectService;
use App\Services\Sql\SqlInspector;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Writes the `up` and `down` scripts of a draft migration, checks them with
 * the guard, and publishes (ADR-031). A published migration is frozen, so this
 * page serves drafts only: a migration that is no longer one is sent to its
 * read-only page.
 *
 * Saving a draft is not guarded; the guard runs on "Check" and on "Publish",
 * and a publish the guard refuses leaves the draft saved.
 */
#[Title('Migration editor')]
class MigrationEditor extends Component
{
    private const SCRIPT_LABELS = ['up_sql' => 'Up script', 'down_sql' => 'Down script', 'targets' => 'Project'];

    private const STATEMENT_PREVIEW_LENGTH = 400;

    public MigrationProject $project;

    /** The saved draft, once there is one. */
    #[Locked]
    public ?int $migrationId = null;

    public string $title = '';

    public string $timeoutSeconds = '';

    public string $upSql = '';

    public string $downSql = '';

    /**
     * What the guard refused, with the statement each message is about.
     *
     * @var list<array{script: string, message: string, statement: ?string}>
     */
    #[Locked]
    public array $violations = [];

    /** True after a check or a refused publish, until a script changes. */
    #[Locked]
    public bool $checked = false;

    /** The transaction mode the migration would be published with (a MigrationTxMode value). */
    #[Locked]
    public ?string $txMode = null;

    public ?string $notice = null;

    /** Livewire updates do not pass through the route's flag middleware, so each request re-checks it. */
    public function boot(): void
    {
        abort_unless(config('queryproxy.migrations.enabled'), 404);
    }

    public function mount(MigrationProject $project, ?int $migration = null)
    {
        abort_unless($project->team_id === $this->team()->id, 404);

        $this->project = $project;

        if ($migration === null) {
            $this->authorize('create', [ProjectMigration::class, $project]);

            return null;
        }

        $draft = $project->migrations()->findOrFail($migration);
        $this->authorize('update', $draft);

        if (! $draft->isDraft()) {
            return $this->redirectRoute('migrations.show', ['project' => $project->id, 'migration' => $draft->id]);
        }

        $this->migrationId = $draft->id;
        $this->title = $draft->title;
        $this->timeoutSeconds = $draft->timeout_seconds === null ? '' : (string) $draft->timeout_seconds;
        $this->upSql = $draft->up_sql;
        $this->downSql = (string) $draft->down_sql;

        return null;
    }

    private function team(): Team
    {
        return auth()->user()->currentTeam() ?? abort(403);
    }

    /** A script changed: what the guard said about the old text no longer applies. */
    public function updatedUpSql(): void
    {
        $this->forgetCheck();
    }

    public function updatedDownSql(): void
    {
        $this->forgetCheck();
    }

    private function forgetCheck(): void
    {
        $this->checked = false;
        $this->violations = [];
        $this->txMode = null;
    }

    public function saveDraft(MigrationAuthoringService $authoring): void
    {
        $this->notice = null;
        $this->persist($authoring);
        $this->notice = 'Draft saved.';
    }

    /** What the guard says, without saving anything. */
    public function check(MigrationAuthoringService $authoring): void
    {
        $this->authorize('create', [ProjectMigration::class, $this->project]);
        $this->notice = null;

        $this->runCheck($authoring);
    }

    public function publish(MigrationAuthoringService $authoring): void
    {
        $this->notice = null;

        $draft = $this->persist($authoring);

        if (! $this->runCheck($authoring)) {
            $this->notice = 'The draft is saved, but it was not published: the guard refused the scripts.';

            return;
        }

        $published = $authoring->publish($draft, auth()->user());

        session()->flash('status', "Migration #{$published->sequence} is published.");

        $this->redirectRoute('migrations.show', ['project' => $this->project->id, 'migration' => $published->id]);
    }

    /**
     * Create the draft, or write the open one. The first save of a new
     * migration moves the address to the edit URL without a navigation, so a
     * reload lands on the draft.
     */
    private function persist(MigrationAuthoringService $authoring): ProjectMigration
    {
        $user = auth()->user();
        $timeout = $this->parsedTimeout();

        if ($this->migrationId === null) {
            $draft = $authoring->createDraft($this->project, $user, $this->title, $this->upSql, $this->downSql, $timeout);
            $this->migrationId = $draft->id;

            $address = route('migrations.edit', ['project' => $this->project->id, 'migration' => $draft->id], absolute: false);
            $this->js('history.replaceState(history.state, "", '.Js::from($address).')');

            return $draft;
        }

        $draft = $this->project->migrations()->findOrFail($this->migrationId);

        return $authoring->updateDraft($draft, $user, $this->title, $this->upSql, $this->downSql, $timeout);
    }

    private function parsedTimeout(): ?int
    {
        $raw = trim($this->timeoutSeconds);

        if ($raw === '') {
            return null;
        }

        if (! ctype_digit($raw)) {
            throw ValidationException::withMessages(['timeout_seconds' => 'The timeout must be a whole number of seconds.']);
        }

        return (int) $raw;
    }

    /** @return bool whether the guard accepts both scripts */
    private function runCheck(MigrationAuthoringService $authoring): bool
    {
        if (trim($this->upSql) === '') {
            throw ValidationException::withMessages(['up_sql' => 'The up script may not be empty.']);
        }

        $review = $authoring->review($this->project, $this->upSql, $this->downSql);
        $sources = ['up_sql' => $this->upSql, 'down_sql' => $this->downSql];

        $this->violations = [];

        foreach ($review['violations'] as $field => $messages) {
            $statements = null;

            foreach ($messages as $message) {
                $statement = null;

                if (isset($sources[$field]) && preg_match('/^Statement (\d+):/', $message, $position) === 1) {
                    $statements ??= $this->statementsOf($sources[$field]);
                    $statement = isset($statements[(int) $position[1] - 1])
                        ? Str::limit($statements[(int) $position[1] - 1], self::STATEMENT_PREVIEW_LENGTH)
                        : null;
                }

                $this->violations[] = [
                    'script' => self::SCRIPT_LABELS[$field] ?? 'Script',
                    'message' => $message,
                    'statement' => $statement,
                ];
            }
        }

        $this->checked = true;
        $this->txMode = $review['tx_mode']?->value;

        return $this->violations === [];
    }

    /** @return list<string> the statements of a script, or none when the guard cannot read it */
    private function statementsOf(string $sql): array
    {
        try {
            return app(SqlInspector::class)->splitStatements($sql);
        } catch (InvalidArgumentException) {
            return [];
        }
    }

    public function render(MigrationProjectService $projects)
    {
        $drivers = $projects->targetDrivers($this->project);

        return view('livewire.migrations.migration-editor', [
            'drivers' => $drivers,
            // CodeMirror dialect of the project's targets (they share one SQL family).
            'editorDriver' => $drivers[0]->value ?? null,
            'hasMysqlFamilyTarget' => collect($drivers)->contains(fn (DbDriver $driver) => $driver !== DbDriver::Pgsql),
            'timeoutCeiling' => (int) config('queryproxy.migrations.timeout'),
        ]);
    }
}
