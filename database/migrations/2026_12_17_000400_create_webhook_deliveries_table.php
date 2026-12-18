<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Retain the delivery identity without storing the signature or the push payload. */
    public function up(): void
    {
        Schema::create('webhook_deliveries', function (Blueprint $table) {
            $table->string('provider', 32);
            $table->uuid('delivery_id');
            $table->string('event_type', 32);
            $table->timestampTz('received_at', 6);
            $table->primary(['provider', 'delivery_id']);
        });
    }

    /** Drop the delivery ledger independently of the queue. */
    public function down(): void
    {
        Schema::dropIfExists('webhook_deliveries');
    }
};
