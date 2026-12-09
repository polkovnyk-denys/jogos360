<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bot_bot_messages', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->string('locale', 8);
            $table->string('slot', 48);
            $table->longText('body')->nullable();
            $table->string('media_kind', 24)->nullable();
            $table->text('file_id')->nullable();
            $table->text('url')->nullable();
            $table->primary(['store_id', 'locale', 'slot'], 'gc9_pk');
            $table->foreign(['store_id'], 'gc9_f0')->references(['id'])->on('bot_stores');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_bot_messages');
    }
};
