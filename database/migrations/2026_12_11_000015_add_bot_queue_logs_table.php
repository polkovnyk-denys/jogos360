<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bot_queue_logs', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->id();
            $table->bigInteger('store_id')->nullable();
            $table->string('queue', 32);
            $table->string('status', 24);
            $table->string('reference', 192)->nullable();
            $table->bigInteger('user_id')->nullable();
            $table->string('summary', 255);
            $table->bigInteger('created_at');
            $table->index(['created_at', 'id'], 'bql_created_idx');
            $table->index(['queue', 'created_at'], 'bql_queue_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_queue_logs');
    }
};
