<?php

namespace App\Services\Migrations;

use App\Enums\AuditEvent;
use App\Enums\MigrationRunKind;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationStepStatus;
use App\Enums\MigrationTargetState;
use App\Enums\MigrationTxMode;
use App\Enums\ProjectMigrationStatus;
use App\Models\MigrationProject;
use App\Models\MigrationRun;
use App\Models\MigrationStep;
use App\Models\MigrationTarget;
use App\Models\ProjectMigration;
use App\Models\User;
use App\Services\Sql\SqlInspector;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Writing, publishing and withdrawing migrations (ADR-031).
 *
 * A draft is edited freely. Publishing runs the guard in migration mode on
 * both scripts, decides the transaction mode, hands out the project's next
 * sequence number and freezes the content with a checksum, all in one
 * transaction. After that the migration never changes; a mistake is fixed by
 * a new migration. A published migration that is applied nowhere and is in no
 * open run can be withdrawn; its number is not reused. When it failed and left
 * targets locked, a dba withdraws it and the locks are lifted with it, as long
 * as every one of them says `not_applied`.
 *
 * Every state change is a conditional UPDATE: the row moves only if it still
 * is in the state the caller expects, so an edit and a publish, two
 * publishes, or a publish and a withdraw cannot both win.
 */
class MigrationAuthoringService
{
    public const MAX_TITLE_LENGTH = 255;

    /** Bytes per script. The scripts are stored in longText columns; this bounds what one save may carry. */
    public const MAX_SCRIPT_BYTES = 1048576;

    private const LOCK_MESSAGE = 'A locked target waits on this migration; resolve the lock first.';

    public function __construct(
        private readonly SqlInspector $inspector,
        private readonly MigrationProjectService $projects,
        private readonly MigrationResolutionService $resolutions,
    ) {}

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function createDraft(MigrationProject $project, User $actor, string $title, string $upSql, ?string $downSql = null, ?int $timeoutSeconds = null): ProjectMigration
    {
        Gate::forUser($actor)->authorize('create', [ProjectMigration::class, $project]);

        $fields = $this->cleanFields($title, $upSql, $downSql, $timeoutSeconds);

        return DB::transaction(function () use ($project, $actor, $fields) {
            $migration = new ProjectMigration([
                'project_id' => $project->id,
                'created_by' => $actor->id,
                ...$fields,
            ]);
            $migration->save();

            audit()->record(AuditEvent::MigrationDraftCreated, team: $project->team, actor: $actor, metadata: [
                'project_id' => $project->id,
                'migration_id' => $migration->id,
                'title' => $migration->title,
            ]);

            return $migration;
        });
    }

    /**
     * Change a draft. A published or withdrawn migration is frozen and is refused.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function updateDraft(ProjectMigration $migration, User $actor, string $title, string $upSql, ?string $downSql = null, ?int $timeoutSeconds = null): ProjectMigration
    {
        Gate::forUser($actor)->authorize('update', $migration);

        $fields = $this->cleanFields($title, $upSql, $downSql, $timeoutSeconds);

        DB::transaction(function () use ($migration, $actor, $fields) {
            $claimed = ProjectMigration::query()
                ->whereKey($migration->id)
                ->where('status', ProjectMigrationStatus::Draft->value)
                ->update([...$fields, 'updated_at' => now()]);

            if ($claimed === 0) {
                throw $this->notDraft();
            }

            audit()->record(AuditEvent::MigrationDraftUpdated, team: $migration->project->team, actor: $actor, metadata: [
                'project_id' => $migration->project_id,
                'migration_id' => $migration->id,
                'title' => $fields['title'],
            ]);
        });

        return $migration->refresh();
    }

    /**
     * What the guard says about a pair of scripts for this project, without
     * saving anything: the violations by field, and the transaction mode the
     * migration would be published with (null while it is refused). The scripts
     * are judged against every distinct driver of the project's targets, so a
     * project without targets cannot publish.
     *
     * @return array{violations: array<string, list<string>>, tx_mode: ?MigrationTxMode}
     */
    public function review(MigrationProject $project, string $upSql, ?string $downSql = null): array
    {
        $drivers = $this->projects->targetDrivers($project);

        if ($drivers === []) {
            return ['violations' => ['targets' => ['Add a target to the project before publishing: the scripts are checked against the targets\' database.']], 'tx_mode' => null];
        }

        $violations = ['up_sql' => [], 'down_sql' => []];
        $txMode = null;

        foreach ($drivers as $driver) {
            $up = $this->inspector->inspectMigration($upSql, $driver);
            $violations['up_sql'] = [...$violations['up_sql'], ...$up->violations];
            $txMode ??= $up->txMode;

            if (trim((string) $downSql) !== '') {
                $down = $this->inspector->inspectMigration((string) $downSql, $driver);
                $violations['down_sql'] = [...$violations['down_sql'], ...$down->violations];
            }
        }

        $violations = array_filter(array_map(fn (array $messages) => array_values(array_unique($messages)), $violations));

        return ['violations' => $violations, 'tx_mode' => $violations === [] ? $txMode : null];
    }

    /**
     * Publish a draft: number it, decide its transaction mode and freeze it.
     *
     * The draft is claimed first (a conditional UPDATE that also locks its row),
     * so an edit that races the publish finds it no longer a draft. The scripts
     * are then read back, so the checksum is over exactly what is frozen. The
     * sequence comes from an atomic increment of the project's counter inside
     * the same transaction: two concurrent publishes serialise on that row and
     * get consecutive numbers, and a publish the guard refuses rolls its number
     * back with everything else.
     *
     * @throws AuthorizationException
     * @throws ValidationException when the migration is not a draft, or the guard refuses a script
     */
    public function publish(ProjectMigration $migration, User $actor): ProjectMigration
    {
        Gate::forUser($actor)->authorize('publish', $migration);

        $project = $migration->project;

        DB::transaction(function () use ($migration, $project, $actor) {
            $claimed = ProjectMigration::query()
                ->whereKey($migration->id)
                ->where('status', ProjectMigrationStatus::Draft->value)
                ->update([
                    'status' => ProjectMigrationStatus::Published->value,
                    'published_by' => $actor->id,
                    'published_at' => now(),
                    'updated_at' => now(),
                ]);

            if ($claimed === 0) {
                throw $this->notDraft();
            }

            $frozen = ProjectMigration::query()->findOrFail($migration->id);
            $review = $this->review($project, $frozen->up_sql, $frozen->down_sql);

            if ($review['violations'] !== []) {
                throw ValidationException::withMessages($this->prefixed($review['violations']));
            }

            MigrationProject::query()->whereKey($project->id)->update([
                'last_sequence' => DB::raw('last_sequence + 1'),
                'updated_at' => now(),
            ]);

            $sequence = (int) MigrationProject::query()->whereKey($project->id)->value('last_sequence');
            $checksum = MigrationChecksum::ofMigration($frozen);

            ProjectMigration::query()->whereKey($migration->id)->update([
                'sequence' => $sequence,
                'tx_mode' => $review['tx_mode']->value,
                'checksum' => $checksum,
            ]);

            audit()->record(AuditEvent::MigrationPublished, team: $project->team, actor: $actor, metadata: [
                'project_id' => $project->id,
                'migration_id' => $migration->id,
                'sequence' => $sequence,
                'title' => $frozen->title,
                'tx_mode' => $review['tx_mode']->value,
                'checksum' => $checksum,
            ]);
        });

        return $migration->refresh();
    }

    /**
     * Withdraw a published migration that no target has and no open run covers.
     *
     * Targets that are locked because this migration was not applied on them are
     * unlocked in the same transaction; only a dba of the team (or a system
     * admin) may do that, and one locked target in any other state refuses the
     * whole withdrawal.
     *
     * The project's target rows are locked before the migration row, the order
     * a run request takes them in, so a withdrawal and a retry of the same
     * migration wait for each other and cannot deadlock: whichever commits
     * first is seen by the other.
     *
     * @param  list<int>|null  $shownTargetIds  the locked targets the actor was told would be unlocked; a lock on any other refuses the withdrawal. Null when nothing was shown
     *
     * @throws AuthorizationException
     * @throws ValidationException when it is not published, was applied (or may have been) on a target, an open run covers it, or a locked target may not be unlocked
     */
    public function withdraw(ProjectMigration $migration, User $actor, ?array $shownTargetIds = null): ProjectMigration
    {
        Gate::forUser($actor)->authorize('withdraw', $migration);

        DB::transaction(function () use ($migration, $actor, $shownTargetIds) {
            // Rows read and nothing else: what is read below stays true until the commit.
            MigrationTarget::query()
                ->where('project_id', $migration->project_id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $claimed = ProjectMigration::query()
                ->whereKey($migration->id)
                ->where('status', ProjectMigrationStatus::Published->value)
                ->update([
                    'status' => ProjectMigrationStatus::Withdrawn->value,
                    'withdrawn_at' => now(),
                    'updated_at' => now(),
                ]);

            if ($claimed === 0) {
                throw ValidationException::withMessages(['migration' => 'Only a published migration can be withdrawn.']);
            }

            // The caller's copy may predate the publish and carry no number: the
            // database row, which the claim above proved to be published, decides.
            $sequence = (int) ProjectMigration::query()->whereKey($migration->id)->value('sequence');

            if ($reason = $this->withdrawBlocker($migration, $sequence)) {
                throw ValidationException::withMessages(['migration' => $reason]);
            }

            $waiting = $this->lockedOn($migration);

            if ($reason = $this->unlockBlocker($waiting, $actor)) {
                throw ValidationException::withMessages(['migration' => $reason]);
            }

            if ($shownTargetIds !== null && $waiting->pluck('id')->diff($shownTargetIds)->isNotEmpty()) {
                throw ValidationException::withMessages(['migration' => 'The targets this migration locked changed; look at them again before you withdraw it.']);
            }

            foreach ($waiting as $target) {
                $this->resolutions->unlockForWithdrawal($target, $actor, $target->lockedStep);
            }

            audit()->record(AuditEvent::MigrationWithdrawn, team: $migration->project->team, actor: $actor, metadata: [
                'project_id' => $migration->project_id,
                'migration_id' => $migration->id,
                'sequence' => $sequence,
                'title' => $migration->title,
            ]);
        });

        return $migration->refresh();
    }

    /**
     * The locked targets that a withdrawal by this user would unlock, for the
     * screens. Empty when no target waits on the migration, and when the
     * withdrawal would be refused. withdraw() checks everything again.
     *
     * @return Collection<int, MigrationTarget>
     */
    public function unlockedByWithdrawal(ProjectMigration $migration, User $actor): Collection
    {
        $none = new Collection;

        if ($migration->status !== ProjectMigrationStatus::Published || ! Gate::forUser($actor)->allows('withdraw', $migration)) {
            return $none;
        }

        $waiting = $this->lockedOn($migration);

        if ($waiting->isEmpty()
            || $this->unlockBlocker($waiting, $actor) !== null
            || $this->withdrawBlocker($migration, (int) $migration->sequence) !== null) {
            return $none;
        }

        return $waiting;
    }

    /**
     * The targets that are locked by a step of this migration.
     *
     * @return Collection<int, MigrationTarget>
     */
    private function lockedOn(ProjectMigration $migration): Collection
    {
        return MigrationTarget::query()
            ->with(['lockedStep.run', 'connection', 'project.team'])
            ->where('project_id', $migration->project_id)
            ->where('state', MigrationTargetState::Locked->value)
            ->whereIn('locked_step_id', MigrationStep::query()->where('migration_id', $migration->id)->select('id'))
            ->orderBy('id')
            ->get();
    }

    /**
     * Why the locks on these targets cannot be lifted by a withdrawal, or null
     * when they can (also when there is none).
     *
     * @param  Collection<int, MigrationTarget>  $waiting
     */
    private function unlockBlocker(Collection $waiting, User $actor): ?string
    {
        foreach ($waiting as $target) {
            if (! Gate::forUser($actor)->allows('resolve', [MigrationRun::class, $target])) {
                return self::LOCK_MESSAGE;
            }

            if ($target->active_run_id !== null) {
                return 'A run is open on a target this migration locked; cancel it or let it be decided first.';
            }

            if ($target->lockedStep->status !== MigrationStepStatus::NotApplied) {
                return self::LOCK_MESSAGE;
            }
        }

        return null;
    }

    /**
     * Why a migration cannot be withdrawn, or null when it can.
     *
     * Applied-then-rolled-back migrations are pending again and may go. Anything
     * that may have touched a target stays: an applied or resolved step of an
     * apply or baseline run that was not rolled back, a partial or unknown step
     * of any run, a step that is running, and any migration inside an open
     * run's range. Targets locked on it are judged by unlockBlocker().
     *
     * A `pending` step does not count. In an open run the range check above
     * covers it. In a run that is over it was never started and never will be:
     * pending moves only to running, through MigrationStateMachine::claimStep(),
     * which needs the target to be running that very run, and a run lets go of
     * its target in the transaction that ends it. A statement is recorded, and
     * only then sent, for a running step alone, so such a step sent nothing.
     * The steps after a failed or stopped one stay pending for good.
     *
     * The step of a rollback run is the `down` script: when it succeeded it is
     * the very thing that took the migration back, so only a rollback that is
     * unfinished or in doubt blocks. The apply step it undid carries
     * rolled_back_at and is skipped like any rolled-back step.
     */
    private function withdrawBlocker(ProjectMigration $migration, int $sequence): ?string
    {
        $openRunCovers = MigrationRun::query()
            ->where('project_id', $migration->project_id)
            ->whereIn('status', array_map(fn (MigrationRunStatus $status) => $status->value, MigrationRunStatus::open()))
            ->where('from_sequence', '<=', $sequence)
            ->where('to_sequence', '>=', $sequence)
            ->exists();

        if ($openRunCovers) {
            return 'An open run covers this migration; withdraw it after the run is over.';
        }

        $values = fn (array $statuses) => array_map(fn (MigrationStepStatus $status) => $status->value, $statuses);
        $inDoubt = [
            MigrationStepStatus::Running,
            MigrationStepStatus::Committing,
            MigrationStepStatus::Partial,
            MigrationStepStatus::Unknown,
        ];

        $touchedTarget = MigrationStep::query()
            ->join('migration_runs', 'migration_runs.id', '=', 'migration_steps.run_id')
            ->where('migration_steps.migration_id', $migration->id)
            ->where(function ($query) use ($values, $inDoubt) {
                $query
                    ->where(fn ($rollback) => $rollback
                        ->where('migration_runs.kind', MigrationRunKind::Rollback->value)
                        ->whereIn('migration_steps.status', $values($inDoubt)))
                    ->orWhere(fn ($forward) => $forward
                        ->where('migration_runs.kind', '!=', MigrationRunKind::Rollback->value)
                        ->whereNull('migration_steps.rolled_back_at')
                        ->whereIn('migration_steps.status', $values([
                            ...$inDoubt,
                            MigrationStepStatus::Applied,
                            MigrationStepStatus::ResolvedApplied,
                        ])));
            })
            ->exists();

        if ($touchedTarget) {
            return 'This migration was applied to a target, or may have been; it cannot be withdrawn.';
        }

        return null;
    }

    /**
     * @return array{title: string, up_sql: string, down_sql: ?string, timeout_seconds: ?int}
     */
    private function cleanFields(string $title, string $upSql, ?string $downSql, ?int $timeoutSeconds): array
    {
        $title = trim($title);
        $downSql = trim((string) $downSql) === '' ? null : $downSql;

        $errors = [];

        if ($title === '') {
            $errors['title'] = 'A migration needs a title.';
        } elseif (mb_strlen($title) > self::MAX_TITLE_LENGTH) {
            $errors['title'] = 'The title may not be longer than '.self::MAX_TITLE_LENGTH.' characters.';
        }

        if (trim($upSql) === '') {
            $errors['up_sql'] = 'The up script may not be empty.';
        } elseif (strlen($upSql) > self::MAX_SCRIPT_BYTES) {
            $errors['up_sql'] = 'The up script may not be larger than '.self::MAX_SCRIPT_BYTES.' bytes.';
        }

        if ($downSql !== null && strlen($downSql) > self::MAX_SCRIPT_BYTES) {
            $errors['down_sql'] = 'The down script may not be larger than '.self::MAX_SCRIPT_BYTES.' bytes.';
        }

        $ceiling = (int) config('queryproxy.migrations.timeout');

        if ($timeoutSeconds !== null && ($timeoutSeconds < 1 || $timeoutSeconds > $ceiling)) {
            $errors['timeout_seconds'] = "The timeout must be between 1 and {$ceiling} seconds.";
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return ['title' => $title, 'up_sql' => $upSql, 'down_sql' => $downSql, 'timeout_seconds' => $timeoutSeconds];
    }

    /**
     * Messages for a form: the script a violation belongs to is named in it.
     *
     * @param  array<string, list<string>>  $violations
     * @return array<string, list<string>>
     */
    private function prefixed(array $violations): array
    {
        $labels = ['up_sql' => 'Up script', 'down_sql' => 'Down script'];
        $messages = [];

        foreach ($violations as $field => $list) {
            foreach ($list as $violation) {
                $messages[$field][] = isset($labels[$field]) ? "{$labels[$field]}: {$violation}" : $violation;
            }
        }

        return $messages;
    }

    private function notDraft(): ValidationException
    {
        return ValidationException::withMessages(['migration' => 'This migration is no longer a draft; a published migration cannot be changed. Write a new migration instead.']);
    }
}
