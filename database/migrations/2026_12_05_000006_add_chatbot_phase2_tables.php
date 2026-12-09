<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bot_promo_codes', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('id');
            $table->string('code', 32);
            $table->integer('percent');
            $table->bigInteger('course_id')->default(0);
            $table->integer('max_uses')->default(0);
            $table->integer('uses')->default(0);
            $table->bigInteger('expires_at')->nullable();
            $table->integer('enabled')->default(1);
            $table->bigInteger('created_at');
            $table->primary(['store_id', 'id'], 'gc3_pk');
            $table->unique(['store_id', 'code'], 'gc3_i0');
            $table->foreign(['store_id'], 'gc3_f0')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_gifts', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('id');
            $table->string('token', 48);
            $table->bigInteger('course_id');
            $table->integer('days');
            $table->bigInteger('buyer_user_id')->nullable();
            $table->string('source', 64);
            $table->string('state', 24)->default('pending');
            $table->bigInteger('claimed_by')->nullable();
            $table->bigInteger('claimed_at')->nullable();
            $table->bigInteger('created_at');
            $table->primary(['store_id', 'id'], 'gc4_pk');
            $table->unique(['store_id', 'token'], 'gc4_i0');
            $table->foreign(['store_id', 'course_id'], 'gc4_f0')->references(['store_id', 'id'])->on('bot_courses');
            $table->foreign(['store_id'], 'gc4_f1')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_donations', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('id');
            $table->string('reference', 96);
            $table->string('claim_hash', 64)->nullable();
            $table->bigInteger('user_id')->nullable();
            $table->string('channel', 16);
            $table->string('provider', 32);
            $table->string('gateway_id', 192)->nullable();
            $table->text('gateway_payment')->nullable();
            $table->integer('amount');
            $table->string('currency', 12);
            $table->longText('manual_instructions')->nullable();
            $table->string('transfer_reference', 120)->nullable();
            $table->string('buyer_email', 254)->nullable();
            $table->string('locale', 2)->nullable();
            $table->string('state', 24)->default('pending');
            $table->bigInteger('created_at');
            $table->bigInteger('paid_at')->nullable();
            $table->primary(['store_id', 'id'], 'gc5_pk');
            $table->unique(['store_id', 'reference'], 'gc5_i0');
            $table->unique(['store_id', 'claim_hash'], 'gc5_i1');
            $table->unique(['store_id', 'provider', 'gateway_id'], 'gc5_i2');
            $table->foreign(['store_id'], 'gc5_f0')->references(['id'])->on('bot_stores');
        });

        Schema::table('bot_orders', function (Blueprint $table): void {
            $table->bigInteger('promo_id')->nullable();
            $table->string('promo_code', 32)->nullable();
            $table->bigInteger('gift_id')->nullable();
        });

        Schema::table('bot_external_orders', function (Blueprint $table): void {
            $table->bigInteger('promo_id')->nullable();
            $table->string('promo_code', 32)->nullable();
            $table->bigInteger('gift_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bot_external_orders', function (Blueprint $table): void {
            $table->dropColumn(['promo_id', 'promo_code', 'gift_id']);
        });
        Schema::table('bot_orders', function (Blueprint $table): void {
            $table->dropColumn(['promo_id', 'promo_code', 'gift_id']);
        });
        Schema::dropIfExists('bot_donations');
        Schema::dropIfExists('bot_gifts');
        Schema::dropIfExists('bot_promo_codes');
    }
};
