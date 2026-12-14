<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        Schema::create('bot_payment_systems', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('id');
            $table->string('public_id', 32);
            $table->string('provider', 32);
            $table->text('title');
            $table->string('default_currency', 12)->nullable();
            $table->text('currencies');
            $table->bigInteger('created_at');
            $table->primary(['store_id', 'id'], 'gp17_ps_pk');
            $table->unique(['store_id', 'public_id'], 'gp17_ps_pub');
            $table->foreign(['store_id'], 'gp17_ps_f0')->references(['id'])->on('bot_stores');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_payment_systems');
    }
};
