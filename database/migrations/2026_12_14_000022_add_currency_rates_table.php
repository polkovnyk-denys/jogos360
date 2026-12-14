<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        Schema::create('bot_currency_rates', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->string('code', 16)->primary();
            $table->decimal('rate_per_usd', 24, 10);
            $table->bigInteger('updated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_currency_rates');
    }
};
