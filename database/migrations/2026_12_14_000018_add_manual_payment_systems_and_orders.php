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
            $table->longText('details')->nullable();
        });

        Schema::create('bot_manual_orders', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('id');
            $table->bigInteger('user_id');
            $table->string('username', 64)->nullable();
            $table->string('first_name', 128)->nullable();
            $table->bigInteger('product_id');
            $table->bigInteger('tariff_id');
            $table->bigInteger('payment_system_id')->nullable();
            $table->text('payment_title');
            $table->string('currency', 12);
            $table->bigInteger('amount');
            $table->bigInteger('days');
            $table->bigInteger('promo_id')->nullable();
            $table->string('promo_code', 64)->nullable();
            $table->string('receipt_kind', 32);
            $table->text('receipt_file_id')->nullable();
            $table->longText('receipt_text')->nullable();
            $table->string('state', 16)->default('pending');
            $table->bigInteger('created_at');
            $table->bigInteger('reviewed_at')->nullable();
            $table->bigInteger('reviewed_by')->nullable();
            $table->primary(['store_id', 'id'], 'gp18_mo_pk');
            $table->index(['store_id', 'user_id', 'state'], 'gp18_mo_i0');
            $table->index(['store_id', 'tariff_id', 'id'], 'gp18_mo_i1');
            $table->foreign(['store_id'], 'gp18_mo_f0')->references(['id'])->on('bot_stores');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_manual_orders');
        Schema::table('bot_payment_systems', function (Blueprint $table): void {
            $table->dropColumn('details');
        });
    }
};
