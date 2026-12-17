<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        Schema::create('bot_promo_tariffs', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('promo_id');
            $table->bigInteger('tariff_id');
            $table->primary(['store_id', 'promo_id', 'tariff_id'], 'gp35_pt_pk');
            $table->index(['store_id', 'tariff_id'], 'gp35_pt_i0');
            $table->foreign(['store_id', 'promo_id'], 'gp35_pt_f0')->references(['store_id', 'id'])->on('bot_promo_codes')->onDelete('cascade');
            $table->foreign(['store_id', 'tariff_id'], 'gp35_pt_f1')->references(['store_id', 'id'])->on('bot_tariffs')->onDelete('cascade');
            $table->foreign(['store_id'], 'gp35_pt_f2')->references(['id'])->on('bot_stores');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_promo_tariffs');
    }
};
