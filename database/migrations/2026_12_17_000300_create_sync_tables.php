<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A failed attempt remains visible without advancing the source checkpoint. */
    public function up(): void
    {
        Schema::create('sync_states', function (Blueprint $table) {
            $table->string('source', 32)->primary();
            $table->timestampTz('checkpoint_at', 6);
        });

        Schema::create('sync_runs', function (Blueprint $table) {
            $table->id();
            $table->string('source', 32);
            $table->string('mode', 32);
            $table->timestampTz('started_at', 6);
            $table->timestampTz('finished_at', 6)->nullable();
            $table->string('status', 16)->default('running');
            $table->integer('seen')->default(0);
            $table->integer('updated')->default(0);
            $table->integer('skipped')->default(0);
            $table->integer('hidden')->default(0);
            $table->string('error_code', 64)->nullable();

            $table->index(['source', 'started_at']);
        });
    }

    /** Remove both synchronization records together. */
    public function down(): void
    {
        Schema::dropIfExists('sync_runs');
        Schema::dropIfExists('sync_states');
    }
};
