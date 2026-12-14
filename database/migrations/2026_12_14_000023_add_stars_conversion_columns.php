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
            $table->integer('stars_usd_rate_x1000')->nullable();
        });

        Schema::table('bot_orders', function (Blueprint $table): void {
            $table->string('quote_currency', 12)->nullable();
            $table->bigInteger('quote_amount')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bot_orders', function (Blueprint $table): void {
            $table->dropColumn(['quote_currency', 'quote_amount']);
        });

        Schema::table('bot_payment_systems', function (Blueprint $table): void {
            $table->dropColumn('stars_usd_rate_x1000');
        });
    }
};
