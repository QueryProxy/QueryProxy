<?php

namespace App\Notifications\Concerns;

use App\Enums\MigrationRunKind;
use App\Models\MigrationRun;
use Illuminate\Support\Facades\Route;

/**
 * How the migration run notifications name a run and where they send the
 * reader. The text carries names and numbers only: no SQL, no error message,
 * no reviewer note (those are read in the app).
 */
trait DescribesMigrationRun
{
    /** "apply of migrations 3-5" / "rollback of migration 4", on a connection of a project. */
    protected function runSummary(MigrationRun $run): string
    {
        $range = $run->from_sequence === $run->to_sequence
            ? 'migration '.$run->from_sequence
            : sprintf('migrations %d-%d', $run->from_sequence, $run->to_sequence);

        return sprintf(
            '%s of %s on %s (project %s)',
            $run->kind === MigrationRunKind::Rollback ? 'rollback' : 'apply',
            $range,
            $run->connection->name,
            $run->project->name,
        );
    }

    /**
     * The run page, once it exists (named `migrations.runs.show`); until then
     * the migrations index, which every recipient can open.
     */
    protected function runUrl(MigrationRun $run): string
    {
        return Route::has('migrations.runs.show')
            ? route('migrations.runs.show', $run)
            : url('/migrations');
    }
}
