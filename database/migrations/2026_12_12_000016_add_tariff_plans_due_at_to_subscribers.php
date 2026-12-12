<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        Schema::table('bot_subscribers', function (Blueprint $table): void {
            $table->bigInteger('tariff_plans_due_at')->nullable();
            $table->index(['store_id', 'tariff_plans_due_at'], 'bot_sub_tariff_due_idx');
        });
    }

    public function down(): void
    {
        Schema::table('bot_subscribers', function (Blueprint $table): void {
            $table->dropIndex('bot_sub_tariff_due_idx');
            $table->dropColumn('tariff_plans_due_at');
        });
    }
};
