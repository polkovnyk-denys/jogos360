<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bot_external_order_context', function (Blueprint $table): void {
            $table->string('locale', 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bot_external_order_context', function (Blueprint $table): void {
            $table->dropColumn('locale');
        });
    }
};
