<?php

use App\Support\SqlServerReferentialActions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The migration slot of a connection (ADR-031): at most one migration step runs
 * on a target connection at a time, across projects. The slot is a row that is
 * taken and released with conditional UPDATEs, so it does not depend on a
 * cache lock whose TTL a long migration would outlive.
 *
 * step_id is a plain column, not a key: the step may be deleted with its run
 * while the row stays, and a second cascade path would be refused on SQL Server.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('connection_migration_slots', function (Blueprint $table) {
            $table->id();
            SqlServerReferentialActions::cascadeOnDelete($table, $table->foreignId('connection_id')->unique()->constrained('connections'));
            // The step that holds the slot; null while it is free.
            $table->unsignedBigInteger('step_id')->nullable();
            $table->timestamp('acquired_at')->nullable();
            $table->timestamp('lease_expires_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('connection_migration_slots');
    }
};
