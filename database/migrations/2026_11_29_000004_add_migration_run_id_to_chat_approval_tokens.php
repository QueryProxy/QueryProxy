<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A chat approval token answers one message: the card of a query request or of
 * a migration run (ADR-031), so each row names one of the two.
 *
 * migration_run_id is a plain column: a cascading key to migration_runs would
 * give SQL Server a second cascade path from connections (error 1785), and a
 * token left behind by a deleted run matches nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_approval_tokens', function (Blueprint $table) {
            $table->unsignedBigInteger('query_request_id')->nullable()->change();
            $table->unsignedBigInteger('migration_run_id')->nullable()->after('query_request_id')->index();
        });
    }

    public function down(): void
    {
        // Run tokens have no request to point at; the old schema cannot hold them.
        DB::table('chat_approval_tokens')->whereNull('query_request_id')->delete();

        Schema::table('chat_approval_tokens', function (Blueprint $table) {
            $table->dropIndex(['migration_run_id']);
            $table->dropColumn('migration_run_id');
        });

        Schema::table('chat_approval_tokens', function (Blueprint $table) {
            $table->unsignedBigInteger('query_request_id')->nullable(false)->change();
        });
    }
};
