<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bot_subscribers', function (Blueprint $table): void {
            $table->string('username', 64)->nullable();
            $table->string('first_name', 128)->nullable();
            $table->bigInteger('utm_id')->nullable();
        });

        Schema::create('bot_required_chats', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('chat_id');
            $table->text('title');
            $table->text('invite_url');
            $table->primary(['store_id', 'chat_id'], 'gc0_pk');
            $table->foreign(['store_id'], 'gc0_f0')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_utm_links', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('id');
            $table->string('code', 48);
            $table->text('name');
            $table->bigInteger('course_id')->default(0);
            $table->bigInteger('clicks')->default(0);
            $table->bigInteger('created_at');
            $table->primary(['store_id', 'id'], 'gc1_pk');
            $table->unique(['store_id', 'code'], 'gc1_i0');
            $table->foreign(['store_id'], 'gc1_f0')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_utm_visits', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('utm_id');
            $table->bigInteger('user_id');
            $table->integer('is_new')->default(0);
            $table->bigInteger('visited_at');
            $table->primary(['store_id', 'utm_id', 'user_id'], 'gc2_pk');
            $table->foreign(['store_id', 'utm_id'], 'gc2_f0')->references(['store_id', 'id'])->on('bot_utm_links');
            $table->foreign(['store_id'], 'gc2_f1')->references(['id'])->on('bot_stores');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_utm_visits');
        Schema::dropIfExists('bot_utm_links');
        Schema::dropIfExists('bot_required_chats');
        Schema::table('bot_subscribers', function (Blueprint $table): void {
            $table->dropColumn(['username', 'first_name', 'utm_id']);
        });
    }
};
