<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        Schema::create('bot_tariff_resources', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('tariff_id');
            $table->bigInteger('course_id');
            $table->primary(['store_id', 'tariff_id', 'course_id'], 'gp14_tr_pk');
            $table->foreign(['store_id', 'tariff_id'], 'gp14_tr_f0')->references(['store_id', 'id'])->on('bot_tariffs')->onDelete('cascade');
            $table->foreign(['store_id', 'course_id'], 'gp14_tr_f1')->references(['store_id', 'id'])->on('bot_courses')->onDelete('cascade');
            $table->foreign(['store_id'], 'gp14_tr_f2')->references(['id'])->on('bot_stores');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_tariff_resources');
    }
};
