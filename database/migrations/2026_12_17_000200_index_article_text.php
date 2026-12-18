<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Keep ranking weights and Russian stemming in sync on every write. */
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE articles ADD COLUMN search_vector tsvector
            GENERATED ALWAYS AS (
                setweight(to_tsvector('russian', coalesce(title, '')), 'A') ||
                setweight(to_tsvector('russian', coalesce(body_text, '')), 'B')
            ) STORED
            SQL);
        DB::statement('CREATE INDEX articles_search_gin ON articles USING GIN (search_vector)');
    }

    /** PostgreSQL drops the dependent index with the generated column. */
    public function down(): void
    {
        DB::statement('ALTER TABLE articles DROP COLUMN search_vector');
    }
};
