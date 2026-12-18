<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bot_project_managers', function (Blueprint $table): void {
            $table->bigInteger('store_id');
            $table->bigInteger('user_id');
            $table->primary(['store_id', 'user_id']);
            $table->foreign('store_id')->references('id')->on('bot_projects')->cascadeOnDelete();
            $table->foreign('user_id')->references('user_id')->on('bot_platform_authors')->cascadeOnDelete();
        });
        Schema::table('bot_subscribers', function (Blueprint $table): void {
            $table->boolean('blocked')->default(false);
        });
        Schema::table('bot_payments', function (Blueprint $table): void {
            $table->boolean('auto_renew')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('bot_payments', fn (Blueprint $table) => $table->dropColumn('auto_renew'));
        Schema::table('bot_subscribers', fn (Blueprint $table) => $table->dropColumn('blocked'));
        Schema::dropIfExists('bot_project_managers');
    }
};
