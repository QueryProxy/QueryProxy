<?php

namespace App\Services\Migrations;

use App\Enums\AuditEvent;
use App\Enums\DbDriver;
use App\Enums\MigrationRunStatus;
use App\Enums\MigrationTargetState;
use App\Enums\MigrationTxMode;
use App\Models\Connection;
use App\Models\MigrationProject;
use App\Models\MigrationRun;
use App\Models\MigrationTarget;
use App\Models\Team;
use App\Models\User;
use App\Services\Secrets\SecretResolutionException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

/**
 * Projects and their targets (ADR-031): who creates them, which connections
 * may be targets, and when a target may be removed. Every change is audited.
 *
 * A project's targets share one SQL dialect (PostgreSQL, or MySQL/MariaDB).
 * A migration is a script written for a dialect and carries one transaction
 * mode, decided at publish time, so a project that mixed dialects could not
 * publish a migration that is meaningful on all its targets.
 */
class MigrationProjectService
{
    public const MAX_NAME_LENGTH = 255;

    public const MAX_DESCRIPTION_LENGTH = 2000;

    /** Drivers a migration may be applied to in the first release (ADR-031, K-8). */
    private const TARGET_DRIVERS = [DbDriver::Pgsql, DbDriver::Mysql, DbDriver::Mariadb];

    public function __construct(
        private readonly MigrationLedger $ledger,
        private readonly MigrationEngineProbe $probe,
    ) {}

    /**
     * @throws AuthorizationException when the actor may not create projects in the team
     * @throws ValidationException
     */
    public function create(Team $team, User $actor, string $name, ?string $description = null): MigrationProject
    {
        Gate::forUser($actor)->authorize('create', [MigrationProject::class, $team]);

        [$name, $description] = $this->cleanFields($name, $description);
        $this->assertNameFree($team, $name);

        try {
            return DB::transaction(function () use ($team, $actor, $name, $description) {
                $project = new MigrationProject([
                    'team_id' => $team->id,
                    'name' => $name,
                    'description' => $description,
                    'created_by' => $actor->id,
                ]);
                $project->save();

                audit()->record(AuditEvent::MigrationProjectCreated, team: $team, actor: $actor, metadata: [
                    'project_id' => $project->id,
                    'name' => $project->name,
                ]);

                // Reloaded so the column defaults (last_sequence) are on the model.
                return $project->refresh();
            });
        } catch (UniqueConstraintViolationException) {
            throw $this->nameTaken();
        }
    }

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function update(MigrationProject $project, User $actor, string $name, ?string $description = null): MigrationProject
    {
        Gate::forUser($actor)->authorize('update', $project);

        [$name, $description] = $this->cleanFields($name, $description);
        $this->assertNameFree($project->team, $name, $project->id);

        try {
            DB::transaction(function () use ($project, $actor, $name, $description) {
                $previousName = $project->name;

                $project->forceFill(['name' => $name, 'description' => $description])->save();

                audit()->record(AuditEvent::MigrationProjectUpdated, team: $project->team, actor: $actor, metadata: [
                    'project_id' => $project->id,
                    'name' => $project->name,
                    'previous_name' => $previousName,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            throw $this->nameTaken();
        }

        return $project;
    }

    /**
     * Make a connection of the project's team a target of the project. A pgsql
     * connection is asked what server it is first, so CockroachDB and
     * YugabyteDB are refused here and not by a run.
     *
     * @throws AuthorizationException
     * @throws ValidationException when the connection is another team's, uses a driver or server migrations do not support, cannot be reached, is already a target, or has another SQL dialect than the project's targets
     */
    public function addTarget(MigrationProject $project, Connection $connection, User $actor): MigrationTarget
    {
        Gate::forUser($actor)->authorize('manageTargets', $project);

        if ($connection->team_id !== $project->team_id) {
            throw ValidationException::withMessages(['connection' => 'The connection does not belong to the team of this project.']);
        }

        if (! in_array($connection->driver, self::TARGET_DRIVERS, true)) {
            throw ValidationException::withMessages(['connection' => "Migrations are not supported on {$connection->driver->label()} connections; use PostgreSQL, MySQL or MariaDB."]);
        }

        if ($connection->driver === DbDriver::Pgsql) {
            // Refused without asking the server when the project cannot take it anyway.
            $this->assertDialectFits($project, $connection);

            // Outside the transaction: no row stays locked while a server is being asked.
            $this->assertSupportedServer($connection);
        }

        try {
            return DB::transaction(function () use ($project, $connection, $actor) {
                // The project row is the lock two concurrent additions meet on: the
                // dialect is checked after it, so neither sees "no targets yet".
                MigrationProject::query()->whereKey($project->id)->lockForUpdate()->first();

                $this->assertDialectFits($project, $connection);

                $target = new MigrationTarget(['project_id' => $project->id, 'connection_id' => $connection->id]);
                $target->save();

                audit()->record(AuditEvent::MigrationTargetAdded, team: $project->team, actor: $actor, connection: $connection, metadata: [
                    'project_id' => $project->id,
                    'project' => $project->name,
                    'driver' => $connection->driver->value,
                ]);

                return $target;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['connection' => 'The connection is already a target of this project.']);
        }
    }

    /**
     * Take a target away from a project. A target with an open run, a locked
     * target and a target whose ledger holds applied migrations stay: removing
     * it would delete the record of what happened to that database.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function removeTarget(MigrationTarget $target, User $actor): void
    {
        $project = $target->project;
        $connection = $target->connection;

        Gate::forUser($actor)->authorize('manageTargets', $project);

        DB::transaction(function () use ($target, $project, $connection, $actor) {
            // The target row is locked before anything is read: a baseline or a run
            // that holds it commits (and releases it) first, and the checks below
            // then see what it wrote.
            $row = MigrationTarget::query()->whereKey($target->id)->lockForUpdate()->first();

            if ($row === null) {
                throw ValidationException::withMessages(['target' => 'The target was already removed.']);
            }

            $hasOpenRun = MigrationRun::query()
                ->where('project_id', $target->project_id)
                ->where('connection_id', $target->connection_id)
                ->whereIn('status', array_map(fn (MigrationRunStatus $status) => $status->value, MigrationRunStatus::open()))
                ->exists();

            if ($hasOpenRun) {
                throw ValidationException::withMessages(['target' => 'The target has an open run; it cannot be removed until the run is over.']);
            }

            if (! $this->ledger->isEmpty($target)) {
                throw ValidationException::withMessages(['target' => 'Migrations were applied to this target; it cannot be removed.']);
            }

            // Conditional delete: a run that claims the target between the checks
            // above and here makes it match no row.
            $removed = MigrationTarget::query()
                ->whereKey($target->id)
                ->whereNull('active_run_id')
                ->where('state', MigrationTargetState::Ready->value)
                ->delete();

            if ($removed === 0) {
                throw ValidationException::withMessages(['target' => 'The target is running or locked; it cannot be removed.']);
            }

            audit()->record(AuditEvent::MigrationTargetRemoved, team: $project->team, actor: $actor, connection: $connection, metadata: [
                'project_id' => $project->id,
                'project' => $project->name,
            ]);
        });
    }

    /**
     * The distinct drivers of the project's targets, for the guard.
     *
     * @return list<DbDriver>
     */
    public function targetDrivers(MigrationProject $project): array
    {
        $drivers = [];

        foreach ($project->connections()->get() as $connection) {
            $drivers[$connection->driver->value] = $connection->driver;
        }

        return array_values($drivers);
    }

    /** @throws ValidationException */
    private function assertDialectFits(MigrationProject $project, Connection $connection): void
    {
        $family = $this->dialectOf($project);

        if ($family !== null && $family !== $this->dialectOfDriver($connection->driver)) {
            throw ValidationException::withMessages(['connection' => 'All targets of a project must use the same SQL dialect (PostgreSQL, or MySQL/MariaDB).']);
        }
    }

    /**
     * A target whose server cannot be asked is not added. The driver's message
     * names the host, the address it resolved to and the user, so only the kind
     * of failure is shown; the message itself goes to the application log.
     *
     * @throws ValidationException
     */
    private function assertSupportedServer(Connection $connection): void
    {
        try {
            $version = $this->probe->version($connection);
        } catch (Throwable $e) {
            Log::warning('Could not ask a migration target what server it is.', [
                'connection_id' => $connection->id,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            throw ValidationException::withMessages(['connection' => 'The target was not added. QueryProxy must ask the server what it is before migrations may run on it, and '.$this->probeFailure($e).'. Test the connection on the Connections page, then add it again.']);
        }

        if (MigrationEngineProbe::isUnsupportedPgsql($version)) {
            throw ValidationException::withMessages(['connection' => MigrationEngineProbe::UNSUPPORTED_MESSAGE]);
        }
    }

    /** Why the server could not be asked, in words that carry nothing of the connection. */
    private function probeFailure(Throwable $e): string
    {
        if ($e instanceof SecretResolutionException) {
            return 'its password could not be read from the secret store';
        }

        // The factory refuses hosts this instance does not allow.
        if ($e instanceof InvalidArgumentException) {
            return 'this instance does not allow connections to it';
        }

        $message = $e->getMessage();

        return match (true) {
            str_contains($message, 'password authentication failed'), str_contains($message, 'no password supplied') => 'the server refused the login',
            str_contains($message, 'database "') && str_contains($message, 'does not exist') => 'the database does not exist on the server',
            str_contains($message, 'timeout expired') => 'the server did not answer in time',
            // Before the TLS words: an older server ends this refusal with "SSL off".
            str_contains($message, 'pg_hba.conf') => 'the server refused the connection',
            str_contains($message, 'SSL'), str_contains($message, 'certificate') => 'the TLS connection could not be set up',
            default => 'the server could not be reached or refused the connection',
        };
    }

    /** The dialect of the project: its targets' or, with none, that of its published migrations. */
    private function dialectOf(MigrationProject $project): ?string
    {
        foreach ($this->targetDrivers($project) as $driver) {
            return $this->dialectOfDriver($driver);
        }

        $txMode = $project->migrations()->published()->whereNotNull('tx_mode')->orderBy('sequence')->value('tx_mode');

        return match ($txMode) {
            MigrationTxMode::PerStatement->value => 'mysql',
            MigrationTxMode::Transactional->value, MigrationTxMode::NonTransactional->value => 'pgsql',
            default => null,
        };
    }

    private function dialectOfDriver(DbDriver $driver): string
    {
        return $driver === DbDriver::Pgsql ? 'pgsql' : 'mysql';
    }

    /** @return array{0: string, 1: ?string} */
    private function cleanFields(string $name, ?string $description): array
    {
        $name = trim($name);
        $description = $description === null ? null : trim($description);

        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'A project needs a name.']);
        }

        if (mb_strlen($name) > self::MAX_NAME_LENGTH) {
            throw ValidationException::withMessages(['name' => 'The name may not be longer than '.self::MAX_NAME_LENGTH.' characters.']);
        }

        if ($description !== null && mb_strlen($description) > self::MAX_DESCRIPTION_LENGTH) {
            throw ValidationException::withMessages(['description' => 'The description may not be longer than '.self::MAX_DESCRIPTION_LENGTH.' characters.']);
        }

        return [$name, $description === '' ? null : $description];
    }

    private function assertNameFree(Team $team, string $name, ?int $ignoreProjectId = null): void
    {
        $taken = MigrationProject::query()
            ->where('team_id', $team->id)
            ->where('name', $name)
            ->when($ignoreProjectId !== null, fn ($query) => $query->whereKeyNot($ignoreProjectId))
            ->exists();

        if ($taken) {
            throw $this->nameTaken();
        }
    }

    private function nameTaken(): ValidationException
    {
        return ValidationException::withMessages(['name' => 'The team already has a project with this name.']);
    }
}
