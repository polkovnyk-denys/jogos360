<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        Schema::table('bot_payment_systems', function (Blueprint $table): void {
            $table->text('credentials')->nullable();
        });

        Schema::create('bot_crypto_orders', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('id');
            $table->string('reference', 64);
            $table->bigInteger('user_id');
            $table->bigInteger('product_id');
            $table->bigInteger('tariff_id');
            $table->bigInteger('payment_system_id')->nullable();
            $table->text('payment_title');
            $table->string('currency', 12);
            $table->bigInteger('amount');
            $table->bigInteger('days');
            $table->bigInteger('promo_id')->nullable();
            $table->string('promo_code', 64)->nullable();
            $table->string('gateway_id', 64)->nullable();
            $table->text('pay_url')->nullable();
            $table->string('state', 16)->default('pending');
            $table->bigInteger('created_at');
            $table->bigInteger('paid_at')->nullable();
            $table->primary(['store_id', 'id'], 'gp20_co_pk');
            $table->unique(['store_id', 'reference'], 'gp20_co_ref');
            $table->index(['store_id', 'tariff_id', 'id'], 'gp20_co_i0');
            $table->foreign(['store_id'], 'gp20_co_f0')->references(['id'])->on('bot_stores');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_crypto_orders');
        Schema::table('bot_payment_systems', function (Blueprint $table): void {
            $table->dropColumn('credentials');
        });
    }
};
