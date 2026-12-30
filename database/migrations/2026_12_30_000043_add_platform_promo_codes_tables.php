<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        Schema::create('bot_platform_promo_codes', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('id', true);
            $table->string('code', 64)->unique('gp43_pc_u0');
            $table->bigInteger('plan_id');
            $table->integer('duration_days')->default(30);
            $table->integer('max_uses')->default(0);
            $table->integer('uses')->default(0);
            $table->bigInteger('expires_at')->nullable();
            $table->tinyInteger('enabled')->default(1);
            $table->string('note', 255)->nullable();
            $table->bigInteger('created_by')->nullable();
            $table->bigInteger('created_at');
            $table->bigInteger('updated_at');
            $table->index(['enabled', 'expires_at'], 'gp43_pc_i0');
            $table->foreign('plan_id', 'gp43_pc_f0')->references('id')->on('bot_platform_plans');
        });

        Schema::create('bot_platform_promo_redemptions', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('id', true);
            $table->bigInteger('promo_id');
            $table->bigInteger('user_id');
            $table->bigInteger('plan_id');
            $table->integer('duration_days')->default(30);
            $table->bigInteger('period_end')->nullable();
            $table->bigInteger('redeemed_at');
            $table->unique(['promo_id', 'user_id'], 'gp43_pr_u0');
            $table->index(['user_id', 'redeemed_at'], 'gp43_pr_i0');
            $table->foreign('promo_id', 'gp43_pr_f0')->references('id')->on('bot_platform_promo_codes')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_platform_promo_redemptions');
        Schema::dropIfExists('bot_platform_promo_codes');
    }
};
