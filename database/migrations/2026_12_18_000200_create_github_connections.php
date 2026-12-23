<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Scope import snapshots to the configured repository and branch revision. */
    public function up(): void
    {
        Schema::create('github_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('notion_connection_id')->unique()->constrained()->cascadeOnDelete();
            $table->uuid('webhook_id')->unique();
            $table->string('repository', 140);
            $table->string('branch')->default('main');
            $table->unsignedBigInteger('generation')->default(1);
            $table->text('webhook_secret');
            $table->text('access_token')->nullable();
            $table->timestampTz('last_ping_at')->nullable();
        });

        Schema::table('articles', function (Blueprint $table) {
            $table->foreignId('github_connection_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('github_generation')->nullable();
        });
        DB::statement('DROP INDEX articles_source_external_id_scope_unique');
        DB::statement('CREATE UNIQUE INDEX articles_source_external_id_scope_unique
            ON articles (source, external_id, notion_source_id, github_connection_id) NULLS NOT DISTINCT');
        DB::statement('CREATE INDEX articles_github_scope_index
            ON articles (github_connection_id, github_generation) WHERE github_connection_id IS NOT NULL');

        Schema::table('sync_runs', function (Blueprint $table) {
            $table->foreignId('github_connection_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('github_generation')->nullable();
            $table->index(['github_connection_id', 'github_generation', 'started_at'], 'sync_runs_github_scope_started_at_index');
        });
    }

    /** Roll back only when no personal GitHub snapshots can become public. */
    public function down(): void
    {
        DB::statement('LOCK TABLE github_connections IN ACCESS EXCLUSIVE MODE');
        if (DB::table('github_connections')->exists()) {
            throw new RuntimeException('GitHub connections exist. Keep the scoped schema to protect private snapshots.');
        }

        Schema::table('articles', function (Blueprint $table) {
            $table->dropIndex('articles_source_external_id_scope_unique');
            $table->dropIndex('articles_github_scope_index');
            $table->dropConstrainedForeignId('github_connection_id');
            $table->dropColumn('github_generation');
        });
        DB::statement('CREATE UNIQUE INDEX articles_source_external_id_scope_unique
            ON articles (source, external_id, notion_source_id) NULLS NOT DISTINCT');

        Schema::table('sync_runs', function (Blueprint $table) {
            $table->dropIndex('sync_runs_github_scope_started_at_index');
            $table->dropConstrainedForeignId('github_connection_id');
            $table->dropColumn('github_generation');
        });

        Schema::dropIfExists('github_connections');
    }
};
