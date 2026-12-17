<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Keep independent source revisions under a stable local ID. */
    public function up(): void
    {
        Schema::create('articles', function (Blueprint $table) {
            $table->id();
            $table->string('source', 32);
            $table->string('external_id');
            $table->text('title');
            $table->jsonb('blocks');
            $table->text('body_text');
            $table->boolean('published')->default(false);
            $table->timestampTz('source_edited_at', 6)->nullable();
            $table->text('revision');
            $table->timestampsTz(6);

            $table->unique(['source', 'external_id']);
        });
    }

    /** Remove the article store. */
    public function down(): void
    {
        Schema::dropIfExists('articles');
    }
};
