<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Deduplicate deliveries within one connection. */
    public function up(): void
    {
        Schema::create('github_webhook_deliveries', function (Blueprint $table) {
            $table->foreignId('github_connection_id')->constrained()->cascadeOnDelete();
            $table->uuid('delivery_id');
            $table->timestampTz('received_at', 6);
            $table->primary(['github_connection_id', 'delivery_id']);
        });
    }

    /** Drop the connection-scoped delivery ledger. */
    public function down(): void
    {
        Schema::dropIfExists('github_webhook_deliveries');
    }
};
