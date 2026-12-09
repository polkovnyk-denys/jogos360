<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bot_stores', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('id')->primary();
        });
        DB::table('bot_stores')->insert(['id' => 0]);

        Schema::create('bot_projects', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('id');
            $table->text('username');
            $table->longText('token');
            $table->string('route', 64);
            $table->text('secret');
            $table->integer('enabled')->default(1);
            $table->primary(['id'], 'gp0_pk');
            $table->unique(['route'], 'gp0_i0');
            $table->foreign(['id'], 'gp0_f0')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_selections', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('user_id');
            $table->bigInteger('project_id');
            $table->primary(['user_id'], 'gp1_pk');
        });

        Schema::create('bot_platform_authors', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('user_id');
            $table->bigInteger('seen_at')->nullable();
            $table->primary(['user_id'], 'gp2_pk');
        });

        Schema::create('bot_project_owners', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('project_id');
            $table->bigInteger('user_id');
            $table->primary(['project_id'], 'gp3_pk');
            $table->index(['user_id', 'project_id'], 'gp3_i0');
            $table->foreign(['project_id'], 'gp3_f0')->references(['id'])->on('bot_projects');
        });

        Schema::create('bot_announcement_drafts', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('author_id');
            $table->text('audience');
            $table->longText('body')->nullable();
            $table->text('nonce')->nullable();
            $table->longText('recipients')->nullable();
            $table->primary(['author_id'], 'gp4_pk');
        });

        Schema::create('bot_platform_announcements', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('id', true);
            $table->bigInteger('author_id');
            $table->longText('body');
            $table->bigInteger('created_at');
        });

        Schema::create('bot_announcement_deliveries', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('announcement_id');
            $table->bigInteger('user_id');
            $table->string('state', 24)->default('pending');
            $table->bigInteger('due_at');
            $table->integer('attempts')->default(0);
            $table->primary(['announcement_id', 'user_id'], 'gp6_pk');
            $table->index(['state', 'due_at', 'announcement_id'], 'gp6_i0');
            $table->foreign(['announcement_id'], 'gp6_f0')->references(['id'])->on('bot_platform_announcements');
        });

    }

    public function down(): void
    {
        Schema::dropIfExists('bot_announcement_deliveries');
        Schema::dropIfExists('bot_platform_announcements');
        Schema::dropIfExists('bot_announcement_drafts');
        Schema::dropIfExists('bot_project_owners');
        Schema::dropIfExists('bot_platform_authors');
        Schema::dropIfExists('bot_selections');
        Schema::dropIfExists('bot_projects');
        Schema::dropIfExists('bot_stores');
    }
};
