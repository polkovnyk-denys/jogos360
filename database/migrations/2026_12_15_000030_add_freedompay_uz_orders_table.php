<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        Schema::create('bot_freedompay_uz_orders', function (Blueprint $table): void {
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
            $table->string('source_currency', 12)->nullable();
            $table->bigInteger('source_amount')->nullable();
            $table->bigInteger('days');
            $table->bigInteger('promo_id')->nullable();
            $table->string('promo_code', 64)->nullable();
            $table->string('gateway_id', 128)->nullable();
            $table->string('gateway_payment', 128)->nullable();
            $table->text('pay_url')->nullable();
            $table->string('state', 16)->default('pending');
            $table->bigInteger('created_at');
            $table->bigInteger('paid_at')->nullable();
            $table->bigInteger('refunded_at')->nullable();
            $table->primary(['store_id', 'id'], 'gp30_fu_pk');
            $table->unique(['store_id', 'reference'], 'gp30_fu_ref');
            $table->index(['store_id', 'tariff_id', 'id'], 'gp30_fu_i0');
            $table->foreign(['store_id'], 'gp30_fu_f0')->references(['id'])->on('bot_stores');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_freedompay_uz_orders');
    }
};
