<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Keep each OAuth snapshot and checkpoint under its connection and data source. */
    public function up(): void
    {
        Schema::create('notion_connections', function (Blueprint $table) {
            $table->id();
            $table->uuid('workspace_id');
            $table->uuid('user_id');
            $table->uuid('bot_id');
            $table->text('access_token');
            $table->text('refresh_token');
            $table->timestampTz('expires_at')->nullable();
            $table->boolean('needs_reauthorization')->default(false);
            $table->unsignedBigInteger('selection_version')->default(0);
            $table->unique(['workspace_id', 'user_id']);
        });

        Schema::create('notion_sources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('notion_connection_id')->constrained()->cascadeOnDelete();
            $table->uuid('data_source_id');
            $table->text('name');
            $table->timestampTz('checkpoint_at', 6)->nullable();
            $table->unique(['notion_connection_id', 'data_source_id']);
        });

        Schema::table('notion_connections', function (Blueprint $table) {
            $table->foreignId('active_source_id')->nullable()->constrained('notion_sources')->nullOnDelete();
        });

        Schema::table('articles', function (Blueprint $table) {
            $table->foreignId('notion_source_id')->nullable()->constrained()->cascadeOnDelete();
            $table->dropUnique(['source', 'external_id']);
        });
        DB::statement('CREATE UNIQUE INDEX articles_source_external_id_scope_unique
            ON articles (source, external_id, notion_source_id) NULLS NOT DISTINCT');
        DB::statement('CREATE INDEX articles_notion_source_id_index ON articles (notion_source_id)
            WHERE notion_source_id IS NOT NULL');

        Schema::table('sync_runs', function (Blueprint $table) {
            $table->foreignId('notion_source_id')->nullable()->constrained()->cascadeOnDelete();
            $table->index(['notion_source_id', 'started_at']);
        });
    }

    /** Roll back only when private snapshots cannot be exposed by the legacy schema. */
    public function down(): void
    {
        DB::statement('LOCK TABLE notion_connections IN ACCESS EXCLUSIVE MODE');
        if (DB::table('notion_connections')->exists()) {
            throw new RuntimeException('Notion OAuth connections exist. Keep the scoped schema to protect private snapshots.');
        }

        Schema::table('articles', function (Blueprint $table) {
            $table->dropIndex('articles_source_external_id_scope_unique');
            $table->dropIndex(['notion_source_id']);
            $table->dropConstrainedForeignId('notion_source_id');
            $table->unique(['source', 'external_id']);
        });
        Schema::table('sync_runs', function (Blueprint $table) {
            $table->dropIndex(['notion_source_id', 'started_at']);
            $table->dropConstrainedForeignId('notion_source_id');
        });
        Schema::table('notion_connections', function (Blueprint $table) {
            $table->dropConstrainedForeignId('active_source_id');
        });
        Schema::dropIfExists('notion_sources');
        Schema::dropIfExists('notion_connections');
    }
};
