<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bot_forms', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('id');
            $table->text('title');
            $table->text('thanks_text')->nullable();
            $table->integer('enabled')->default(1);
            $table->bigInteger('created_at');
            $table->primary(['store_id', 'id'], 'gc6_pk');
            $table->foreign(['store_id'], 'gc6_f0')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_form_questions', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('id');
            $table->bigInteger('form_id');
            $table->integer('position');
            $table->string('kind', 16);
            $table->text('prompt');
            $table->longText('options')->nullable();
            $table->primary(['store_id', 'id'], 'gc7_pk');
            $table->index(['store_id', 'form_id', 'position', 'id'], 'gc7_i0');
            $table->foreign(['store_id', 'form_id'], 'gc7_f0')->references(['store_id', 'id'])->on('bot_forms');
            $table->foreign(['store_id'], 'gc7_f1')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_form_submissions', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('id');
            $table->bigInteger('form_id');
            $table->bigInteger('user_id');
            $table->longText('answers');
            $table->bigInteger('submitted_at');
            $table->primary(['store_id', 'id'], 'gc8_pk');
            $table->index(['store_id', 'form_id', 'id'], 'gc8_i0');
            $table->foreign(['store_id', 'form_id'], 'gc8_f0')->references(['store_id', 'id'])->on('bot_forms');
            $table->foreign(['store_id'], 'gc8_f1')->references(['id'])->on('bot_stores');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_form_submissions');
        Schema::dropIfExists('bot_form_questions');
        Schema::dropIfExists('bot_forms');
    }
};
