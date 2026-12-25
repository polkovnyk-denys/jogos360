<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $now = time();

        Schema::create('bot_platform_plans', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('id', true);
            $table->string('slug', 32)->unique('gp39_p_u0');
            $table->string('name', 64);
            $table->bigInteger('monthly_price_cents');
            $table->bigInteger('monthly_revenue_limit_cents')->nullable();
            $table->string('currency', 8)->default('USD');
            $table->tinyInteger('is_unlimited')->default(0);
            $table->tinyInteger('is_active')->default(1);
            $table->integer('sort_order')->default(0);
            $table->bigInteger('created_at');
            $table->bigInteger('updated_at');
        });

        DB::table('bot_platform_plans')->insert([
            [
                'slug' => 'launch',
                'name' => 'Launch',
                'monthly_price_cents' => 900,
                'monthly_revenue_limit_cents' => 5000,
                'currency' => 'USD',
                'is_unlimited' => 0,
                'is_active' => 1,
                'sort_order' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'slug' => 'creator',
                'name' => 'Creator',
                'monthly_price_cents' => 1900,
                'monthly_revenue_limit_cents' => 20000,
                'currency' => 'USD',
                'is_unlimited' => 0,
                'is_active' => 1,
                'sort_order' => 2,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'slug' => 'scale',
                'name' => 'Scale',
                'monthly_price_cents' => 2900,
                'monthly_revenue_limit_cents' => 60000,
                'currency' => 'USD',
                'is_unlimited' => 0,
                'is_active' => 1,
                'sort_order' => 3,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'slug' => 'unlimited',
                'name' => 'Unlimited',
                'monthly_price_cents' => 4900,
                'monthly_revenue_limit_cents' => null,
                'currency' => 'USD',
                'is_unlimited' => 1,
                'is_active' => 1,
                'sort_order' => 4,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        Schema::create('bot_platform_subscriptions', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('id', true);
            $table->bigInteger('user_id')->unique('gp39_s_u0');
            $table->bigInteger('plan_id');
            $table->bigInteger('pending_plan_id')->nullable();
            $table->string('status', 24)->default('active');
            $table->bigInteger('price_cents');
            $table->string('currency', 8)->default('USD');
            $table->bigInteger('custom_revenue_limit_cents')->nullable();
            $table->tinyInteger('custom_is_unlimited')->nullable();
            $table->bigInteger('period_start');
            $table->bigInteger('period_end');
            $table->tinyInteger('auto_renew')->default(0);
            $table->bigInteger('created_at');
            $table->bigInteger('updated_at');
            $table->index(['status', 'period_end'], 'gp39_s_i0');
            $table->foreign('plan_id', 'gp39_s_f0')->references('id')->on('bot_platform_plans');
            $table->foreign('pending_plan_id', 'gp39_s_f1')->references('id')->on('bot_platform_plans');
        });

        Schema::create('bot_platform_revenue_periods', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('id', true);
            $table->bigInteger('user_id');
            $table->bigInteger('subscription_id')->nullable();
            $table->bigInteger('period_start');
            $table->bigInteger('period_end');
            $table->bigInteger('revenue_usd_cents')->default(0);
            $table->bigInteger('reserved_revenue_usd_cents')->default(0);
            $table->bigInteger('notified_70_at')->nullable();
            $table->bigInteger('notified_90_at')->nullable();
            $table->bigInteger('notified_100_at')->nullable();
            $table->bigInteger('created_at');
            $table->bigInteger('updated_at');
            $table->unique(['user_id', 'period_start', 'period_end'], 'gp39_rp_u0');
            $table->index(['user_id', 'period_end'], 'gp39_rp_i0');
        });

        Schema::create('bot_platform_revenue_transactions', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('id', true);
            $table->bigInteger('user_id');
            $table->bigInteger('store_id');
            $table->bigInteger('subscription_id')->nullable();
            $table->bigInteger('period_id')->nullable();
            $table->string('source_type', 40);
            $table->string('source_id', 128);
            $table->bigInteger('original_amount_minor');
            $table->string('original_currency', 16);
            $table->decimal('fx_rate_per_usd', 20, 10)->nullable();
            $table->bigInteger('usd_cents')->nullable();
            $table->bigInteger('rate_fetched_at')->nullable();
            $table->string('status', 16)->default('reserved');
            $table->bigInteger('reserved_expires_at')->nullable();
            $table->bigInteger('paid_at')->nullable();
            $table->bigInteger('refunded_at')->nullable();
            $table->bigInteger('created_at');
            $table->bigInteger('updated_at');
            $table->unique(['store_id', 'source_type', 'source_id'], 'gp39_rt_u0');
            $table->index(['user_id', 'status'], 'gp39_rt_i0');
            $table->index(['period_id', 'status'], 'gp39_rt_i1');
            $table->index(['status', 'reserved_expires_at'], 'gp39_rt_i2');
        });

        Schema::create('bot_platform_plan_changes', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('id', true);
            $table->bigInteger('user_id');
            $table->bigInteger('actor_user_id')->nullable();
            $table->string('action', 32);
            $table->bigInteger('from_plan_id')->nullable();
            $table->bigInteger('to_plan_id')->nullable();
            $table->bigInteger('old_limit_cents')->nullable();
            $table->bigInteger('new_limit_cents')->nullable();
            $table->text('note')->nullable();
            $table->bigInteger('created_at');
            $table->index(['user_id', 'created_at'], 'gp39_pc_i0');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_platform_plan_changes');
        Schema::dropIfExists('bot_platform_revenue_transactions');
        Schema::dropIfExists('bot_platform_revenue_periods');
        Schema::dropIfExists('bot_platform_subscriptions');
        Schema::dropIfExists('bot_platform_plans');
    }
};
