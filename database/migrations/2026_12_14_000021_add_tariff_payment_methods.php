<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        Schema::table('bot_tariffs', function (Blueprint $table): void {
            $table->boolean('restrict_payments')->default(false);
        });

        Schema::create('bot_tariff_payment_systems', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('tariff_id');
            $table->bigInteger('payment_system_id');
            $table->primary(['store_id', 'tariff_id', 'payment_system_id'], 'gp21_tp_pk');
            $table->foreign(['store_id', 'tariff_id'], 'gp21_tp_f0')->references(['store_id', 'id'])->on('bot_tariffs')->onDelete('cascade');
            $table->foreign(['store_id', 'payment_system_id'], 'gp21_tp_f1')->references(['store_id', 'id'])->on('bot_payment_systems')->onDelete('cascade');
            $table->foreign(['store_id'], 'gp21_tp_f2')->references(['id'])->on('bot_stores');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_tariff_payment_systems');
        Schema::table('bot_tariffs', function (Blueprint $table): void {
            $table->dropColumn('restrict_payments');
        });
    }
};
