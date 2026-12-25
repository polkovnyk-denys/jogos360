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
        Schema::create('bot_platform_wallets', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('id', true);
            $table->bigInteger('user_id')->unique('gp41_w_u0');
            $table->string('currency', 8)->default('USD');
            $table->bigInteger('balance_minor')->default(0);
            $table->bigInteger('debt_minor')->default(0);
            $table->bigInteger('created_at');
            $table->bigInteger('updated_at');
        });

        Schema::create('bot_platform_wallet_transactions', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('id', true);
            $table->bigInteger('wallet_id');
            $table->bigInteger('user_id');
            $table->string('type', 32);
            $table->string('status', 16)->default('completed');
            $table->bigInteger('amount_minor');
            $table->string('currency', 8)->default('USD');
            $table->bigInteger('balance_before_minor');
            $table->bigInteger('balance_after_minor');
            $table->text('description')->nullable();
            $table->string('payment_id', 128)->nullable();
            $table->bigInteger('subscription_id')->nullable();
            $table->bigInteger('billing_period_id')->nullable();
            $table->string('external_transaction_id', 128)->nullable();
            $table->string('idempotency_key', 128)->nullable()->unique('gp41_wt_u0');
            $table->bigInteger('actor_user_id')->nullable();
            $table->longText('metadata')->nullable();
            $table->bigInteger('created_at');
            $table->bigInteger('completed_at')->nullable();
            $table->index(['user_id', 'created_at'], 'gp41_wt_i0');
            $table->index(['wallet_id', 'status'], 'gp41_wt_i1');
            $table->index(['external_transaction_id'], 'gp41_wt_i2');
            $table->foreign('wallet_id', 'gp41_wt_f0')->references('id')->on('bot_platform_wallets');
        });

        Schema::create('bot_platform_topups', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('id', true);
            $table->bigInteger('user_id');
            $table->bigInteger('wallet_id');
            $table->string('provider', 32);
            $table->bigInteger('payment_system_id')->nullable();
            $table->string('reference', 64)->unique('gp41_tu_u0');
            $table->string('gateway_id', 128)->nullable();
            $table->string('gateway_payment', 128)->nullable();
            $table->bigInteger('usd_cents');
            $table->bigInteger('original_amount_minor');
            $table->string('original_currency', 16)->default('USD');
            $table->decimal('fx_rate_per_usd', 20, 10)->default(1);
            $table->bigInteger('fee_cents')->default(0);
            $table->string('status', 16)->default('pending');
            $table->text('pay_url')->nullable();
            $table->bigInteger('created_at');
            $table->bigInteger('paid_at')->nullable();
            $table->bigInteger('updated_at');
            $table->index(['user_id', 'status'], 'gp41_tu_i0');
            $table->index(['gateway_id'], 'gp41_tu_i1');
            $table->foreign('wallet_id', 'gp41_tu_f0')->references('id')->on('bot_platform_wallets');
        });

        Schema::table('bot_platform_subscriptions', function (Blueprint $table): void {
            $table->bigInteger('grace_period_ends_at')->nullable();
            $table->integer('custom_grace_days')->nullable();
            $table->bigInteger('last_payment_at')->nullable();
            $table->text('last_failure_reason')->nullable();
            $table->bigInteger('notified_due_7_at')->nullable();
            $table->bigInteger('notified_due_3_at')->nullable();
            $table->bigInteger('notified_due_1_at')->nullable();
            $table->bigInteger('notified_grace_end_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bot_platform_subscriptions', function (Blueprint $table): void {
            $table->dropColumn([
                'grace_period_ends_at',
                'custom_grace_days',
                'last_payment_at',
                'last_failure_reason',
                'notified_due_7_at',
                'notified_due_3_at',
                'notified_due_1_at',
                'notified_grace_end_at',
            ]);
        });
        Schema::dropIfExists('bot_platform_topups');
        Schema::dropIfExists('bot_platform_wallet_transactions');
        Schema::dropIfExists('bot_platform_wallets');
    }
};
