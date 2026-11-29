<?php

use App\Support\SqlServerReferentialActions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Migration management (ADR-031): projects, their targets and the migrations
 * themselves. Execution records (runs, steps, statements) are in the next
 * migration.
 *
 * Nothing here uses a driver-specific feature: the application database may be
 * SQLite. That is why migration numbers are handed out from
 * migration_projects.last_sequence with a conditional update instead of a
 * unique index over a nullable column (SQL Server allows one NULL in a unique
 * index, and a project has many drafts).
 *
 * Users are referenced with RESTRICT, like query_requests (ADR-018): users are
 * soft deleted and the history keeps its names.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('migration_projects', function (Blueprint $table) {
            $table->id();
            SqlServerReferentialActions::cascadeOnDelete($table, $table->foreignId('team_id')->constrained('teams'));
            $table->string('name');
            $table->text('description')->nullable();
            // Highest sequence number handed out so far. A number is never reused,
            // not even after the migration that held it is withdrawn.
            $table->unsignedInteger('last_sequence')->default(0);
            SqlServerReferentialActions::restrictOnDelete($table->foreignId('created_by')->nullable()->constrained('users'));
            $table->timestamps();

            $table->unique(['team_id', 'name']);
        });

        // One row per (project, connection): the claim target of the state
        // machine. state ready|running|locked; active_run_id is the open run
        // that holds the pair. active_run_id and locked_step_id are plain
        // columns, not foreign keys: they are set by conditional updates and
        // a key to migration_runs / migration_steps would close a second
        // cascade path from the connection (SQL Server refuses that).
        Schema::create('migration_targets', function (Blueprint $table) {
            $table->id();
            SqlServerReferentialActions::cascadeOnDelete($table, $table->foreignId('project_id')->constrained('migration_projects'));
            SqlServerReferentialActions::cascadeOnDelete($table, $table->foreignId('connection_id')->constrained('connections'));
            $table->string('state', 20)->default('ready');
            $table->unsignedBigInteger('active_run_id')->nullable();
            $table->string('locked_reason', 20)->nullable();
            $table->unsignedBigInteger('locked_step_id')->nullable();
            $table->timestamp('locked_at')->nullable();
            // Optimistic counter: every state machine write adds one.
            $table->unsignedBigInteger('version')->default(0);
            $table->timestamps();

            $table->unique(['project_id', 'connection_id']);
            $table->index('connection_id');
            $table->index('state');
        });

        Schema::create('project_migrations', function (Blueprint $table) {
            $table->id();
            SqlServerReferentialActions::cascadeOnDelete($table, $table->foreignId('project_id')->constrained('migration_projects'));
            // Null while a draft; assigned when the migration is published.
            $table->unsignedInteger('sequence')->nullable();
            $table->string('title');
            $table->string('status', 20)->default('draft');
            $table->longText('up_sql');
            $table->longText('down_sql')->nullable();
            // Decided at publish time (transactional, per_statement, non_transactional).
            $table->string('tx_mode', 20)->nullable();
            // SHA-256 over the frozen scripts, set at publish time.
            $table->string('checksum', 64)->nullable();
            // Optional per-migration limit, at most the instance ceiling.
            $table->unsignedInteger('timeout_seconds')->nullable();
            SqlServerReferentialActions::restrictOnDelete($table->foreignId('created_by')->nullable()->constrained('users'));
            SqlServerReferentialActions::restrictOnDelete($table->foreignId('published_by')->nullable()->constrained('users'));
            $table->timestamp('published_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamps();

            $table->index(['project_id', 'sequence']);
            $table->index(['project_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_migrations');
        Schema::dropIfExists('migration_targets');
        Schema::dropIfExists('migration_projects');
    }
};
