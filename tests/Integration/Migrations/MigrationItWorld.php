<?php

namespace Tests\Integration\Migrations;

use App\Enums\MigrationStepStatus;
use App\Models\Connection;
use App\Models\MigrationProject;
use App\Models\MigrationRun;
use App\Models\MigrationStep;
use App\Models\MigrationTarget;
use App\Models\ProjectMigration;
use App\Models\User;
use App\Services\Approvals\MigrationRunApprovalService;
use App\Services\Migrations\MigrationChecksum;
use App\Services\Migrations\MigrationExecutor;
use App\Services\Migrations\MigrationLedger;
use App\Services\Migrations\MigrationRunService;
use App\Services\Sql\SqlInspector;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PDOException;
use Tests\Integration\IntegrationTarget;

/**
 * A migration project with one target on the real server of an integration
 * test, plus the people who request and approve runs. Migrations are published
 * the way the authoring service leaves them (transaction mode classified by the
 * guard, checksum frozen); runs go through the real request and approval
 * services and are executed by the real MigrationExecutor in this process, one
 * step after the other, as the `migrations` worker would.
 *
 * Tables the migrations create are named {m1}, {m2}, ... in the scripts and
 * dropped again by the IntegrationTarget; {items} and {sink} are the fixtures.
 */
final class MigrationItWorld
{
    public MigrationProject $project;

    public MigrationTarget $target;

    public Connection $connection;

    public User $dba;

    public User $writer;

    private int $sequence = 0;

    private function __construct(public readonly IntegrationTarget $it) {}

    public static function make(IntegrationTarget $it): self
    {
        $world = new self($it);

        $world->connection = $it->connection();
        $world->project = MigrationProject::factory()->create(['team_id' => $it->team->id]);
        $world->target = MigrationTarget::factory()->create([
            'project_id' => $world->project->id,
            'connection_id' => $world->connection->id,
        ]);

        $world->dba = User::factory()->create();
        $it->team->users()->attach($world->dba, ['role' => 'dba']);

        $world->writer = $it->owner;
        $world->connection->grantedUsers()->attach($world->writer, ['access_level' => 'write']);

        return $world;
    }

    /** Replace {m1}.. with this test's table names (dropped at the end) and the fixture placeholders. */
    public function sql(string $template): string
    {
        $template = preg_replace_callback('/\{(m\d+)\}/', function (array $match): string {
            $table = $this->it->table($match[1]);
            $this->it->track($table);

            return $table;
        }, $template);

        return $this->it->sql($template);
    }

    public function publish(string $up, ?string $down = null): ProjectMigration
    {
        $up = $this->sql($up);
        $down = $down === null ? null : $this->sql($down);
        $sequence = ++$this->sequence;

        $migration = ProjectMigration::factory()->create([
            'project_id' => $this->project->id,
            'up_sql' => $up,
            'down_sql' => $down,
        ]);

        $migration->forceFill([
            'sequence' => $sequence,
            'status' => 'published',
            'tx_mode' => app(SqlInspector::class)->inspectMigration($up, $this->connection->driver)->txMode,
            'checksum' => MigrationChecksum::for($up, $down),
            'published_at' => now(),
        ])->save();

        $this->project->forceFill(['last_sequence' => $sequence])->save();

        return $migration->refresh();
    }

    /** Request an apply run and approve it; nothing has run yet. */
    public function approveApply(?int $through = null): MigrationRun
    {
        $run = app(MigrationRunService::class)->requestApply($this->target, $this->writer, $through);
        app(MigrationRunApprovalService::class)->approve($run, $this->dba);

        return $run->refresh();
    }

    public function approveRollback(): MigrationRun
    {
        $run = app(MigrationRunService::class)->requestRollback($this->target, $this->writer);
        app(MigrationRunApprovalService::class)->approve($run, $this->dba);

        return $run->refresh();
    }

    /** Run every pending step of the run, in order, the way the worker takes the chain. */
    public function drain(MigrationRun $run): MigrationRun
    {
        for ($i = 0; $i < 20; $i++) {
            $step = MigrationStep::query()
                ->where('run_id', $run->id)
                ->where('status', MigrationStepStatus::Pending->value)
                ->orderBy('sequence')
                ->first();

            if ($step === null) {
                break;
            }

            app(MigrationExecutor::class)->execute($step, 'it-worker');

            // A step that failed stops the chain: the run is no longer open.
            if (! $run->fresh()->isOpen()) {
                break;
            }
        }

        return $run->refresh();
    }

    public function apply(?int $through = null): MigrationRun
    {
        return $this->drain($this->approveApply($through));
    }

    public function rollback(): MigrationRun
    {
        return $this->drain($this->approveRollback());
    }

    /**
     * Lose the job the approval put on the real `database` queue, before it
     * claims its step:
     *
     *  - refused_claim: the job runs while the application database refuses the
     *    claim, and ends in failed_jobs;
     *  - killed_worker: a worker reserves the job and is never heard of again.
     */
    public function loseQueuedJob(string $how): void
    {
        if ($how === 'killed_worker') {
            Queue::connection('migrations')->pop('migrations');

            return;
        }

        $refusing = true;

        DB::beforeExecuting(function (string $query) use (&$refusing): void {
            if ($refusing && str_starts_with($query, 'update "migration_steps"') && str_contains($query, '"worker_id"')) {
                throw new PDOException('The application database refused the claim.');
            }
        });

        $this->workOnce();
        $refusing = false;
    }

    /** The run has been approved for long enough that the reaper no longer leaves it to the worker. */
    public function ageApproval(MigrationRun $run): void
    {
        MigrationRun::query()->whereKey($run->id)->update(['reviewed_at' => now()->subMinutes(5)]);
    }

    /** One job of the `migrations` queue, taken the way `queue:work` takes it. */
    public function workOnce(): void
    {
        // The failed job store is named in the configuration; point it at this test's application database.
        config(['queue.failed.database' => DB::getDefaultConnection()]);

        Artisan::call('queue:work', ['connection' => 'migrations', '--queue' => 'migrations', '--once' => true]);
    }

    /** Work until no job waits; a reserved one is left to its (dead) worker. */
    public function workQueue(): void
    {
        for ($i = 0; $i < 20 && $this->waitingJobs() > 0; $i++) {
            $this->workOnce();
        }
    }

    public function waitingJobs(): int
    {
        return DB::table('jobs')->where('queue', 'migrations')->whereNull('reserved_at')->count();
    }

    public function step(MigrationRun $run, int $sequence): MigrationStep
    {
        return MigrationStep::query()->where('run_id', $run->id)->where('sequence', $sequence)->firstOrFail();
    }

    /** @return list<int> sequence numbers of the ledger, lowest first */
    public function ledger(): array
    {
        return app(MigrationLedger::class)->applied($this->target)->pluck('sequence')->all();
    }

    /** @return list<int> sequence numbers of the pending migrations */
    public function pending(): array
    {
        return app(MigrationLedger::class)->pending($this->target)->pluck('sequence')->all();
    }
}
