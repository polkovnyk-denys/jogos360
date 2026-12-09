<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bot_orders', function (Blueprint $table): void {
            $table->string('buyer_email', 254)->nullable();
            $table->bigInteger('email_requested_at')->nullable();
        });

        Schema::table('bot_external_order_context', function (Blueprint $table): void {
            $table->string('buyer_email', 254)->nullable();
        });

        Schema::create('bot_service_notifications', function (Blueprint $table): void {
            $table->id();
            $table->string('event_key', 100)->unique();
            $table->text('message')->nullable();
            $table->bigInteger('due_at');
            $table->unsignedInteger('attempts')->default(0);
            $table->bigInteger('sent_at')->nullable();
            $table->index(['sent_at', 'due_at', 'id'], 'bot_service_due');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_service_notifications');
        Schema::table('bot_external_order_context', function (Blueprint $table): void {
            $table->dropColumn('buyer_email');
        });
        Schema::table('bot_orders', function (Blueprint $table): void {
            $table->dropColumn(['buyer_email', 'email_requested_at']);
        });
    }
};
