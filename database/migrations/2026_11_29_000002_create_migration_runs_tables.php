<?php

use App\Support\SqlServerReferentialActions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Execution records of migration management (ADR-031): a run (one approved
 * request), its steps (one per migration) and the statements of each step.
 * A run is not a query_requests row.
 *
 * The ledger of a (project, connection) pair is the set of its applied steps
 * that were not rolled back; it exists only here, never in the target.
 *
 * migration_steps.migration_id is the one key that is not a cascade on SQL
 * Server: a project reaches its steps both through its runs and through its
 * migrations, and SQL Server refuses a second cascade path. See
 * SqlServerReferentialActions.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('migration_runs', function (Blueprint $table) {
            $table->id();
            SqlServerReferentialActions::cascadeOnDelete($table, $table->foreignId('project_id')->constrained('migration_projects'));
            SqlServerReferentialActions::cascadeOnDelete($table, $table->foreignId('connection_id')->constrained('connections'));
            $table->string('kind', 20)->default('apply');
            $table->string('status', 20)->default('pending');
            // The contiguous range of migrations the run covers.
            $table->unsignedInteger('from_sequence');
            $table->unsignedInteger('to_sequence');
            // The run this one retries, when a dba resolved a lock with "retry".
            // A plain column: a self-referencing key adds nothing to integrity here.
            $table->unsignedBigInteger('retry_of_run_id')->nullable();
            SqlServerReferentialActions::restrictOnDelete($table->foreignId('requested_by')->constrained('users'));
            $table->text('note')->nullable();

            // The decision, as on query_requests.
            SqlServerReferentialActions::restrictOnDelete($table->foreignId('reviewed_by')->nullable()->constrained('users'));
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_channel')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamp('reminded_at')->nullable();
            $table->timestamp('chat_renewed_at')->nullable();
            $table->string('slack_channel')->nullable();
            $table->string('slack_ts', 32)->nullable();

            // A stop request (after the current statement, or by cancelling it).
            $table->timestamp('stop_requested_at')->nullable();
            $table->string('stop_mode', 20)->nullable();
            SqlServerReferentialActions::restrictOnDelete($table->foreignId('stop_requested_by')->nullable()->constrained('users'));

            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['project_id', 'connection_id', 'status']);
            $table->index('connection_id');
            $table->index(['status', 'created_at']);
        });

        Schema::create('migration_steps', function (Blueprint $table) {
            $table->id();
            SqlServerReferentialActions::cascadeOnDelete($table, $table->foreignId('run_id')->constrained('migration_runs'));
            SqlServerReferentialActions::cascadeOnDelete($table, $table->foreignId('migration_id')->constrained('project_migrations'));
            $table->unsignedInteger('sequence');
            // Verified again when the step runs; what the run actually executed.
            $table->string('checksum', 64)->nullable();
            $table->string('tx_mode', 20)->nullable();
            $table->string('status', 20)->default('pending');
            // PostgreSQL transaction id, stored before the first statement.
            $table->string('pg_xid', 64)->nullable();
            $table->unsignedBigInteger('backend_pid')->nullable();
            $table->string('backend_session', 64)->nullable();
            // host + pid + boot uuid of the worker that claimed the step.
            $table->string('worker_id')->nullable();
            $table->timestamp('lease_expires_at')->nullable();
            $table->timestamp('heartbeat_at')->nullable();
            $table->unsignedInteger('timeout_seconds')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            // Set on the applied step when a rollback run took the migration back.
            $table->timestamp('rolled_back_at')->nullable();
            // Redacted and masked (ErrorMessageSanitizer) before it is stored.
            $table->text('error_message')->nullable();
            SqlServerReferentialActions::restrictOnDelete($table->foreignId('resolved_by')->nullable()->constrained('users'));
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->unique(['run_id', 'migration_id']);
            $table->index(['run_id', 'sequence']);
            $table->index('migration_id');
            // What the reaper looks for: steps whose worker is gone.
            $table->index(['status', 'lease_expires_at']);
        });

        Schema::create('migration_statement_executions', function (Blueprint $table) {
            $table->id();
            SqlServerReferentialActions::cascadeOnDelete($table, $table->foreignId('step_id')->constrained('migration_steps'));
            // Position of the statement in the script, from 1.
            $table->unsignedInteger('ordinal');
            $table->string('status', 20)->default('started');
            $table->unsignedBigInteger('affected_rows')->nullable();
            $table->unsignedBigInteger('duration_ms')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            // The row is the intent record: a second one for the same
            // statement means a double execution, so the database refuses it.
            $table->unique(['step_id', 'ordinal']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('migration_statement_executions');
        Schema::dropIfExists('migration_steps');
        Schema::dropIfExists('migration_runs');
    }
};
