<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        Schema::create('bot_telegram_events', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('id');
            $table->bigInteger('user_id')->nullable();
            $table->string('event_type', 24);
            $table->string('ref', 64)->nullable();
            $table->bigInteger('created_at');
            $table->primary(['store_id', 'id'], 'gp37_te_pk');
            $table->index(['store_id', 'event_type', 'created_at'], 'gp37_te_i0');
            $table->foreign(['store_id'], 'gp37_te_f0')->references(['id'])->on('bot_stores');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_telegram_events');
    }
};
