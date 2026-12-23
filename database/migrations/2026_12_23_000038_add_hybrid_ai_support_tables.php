<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        // Platform-level hybrid support (AI first line + human managers) for sellers of the main bot.
        // Deliberately separate from the per-store buyer tables `bot_support_*`.
        Schema::create('bot_ai_support_tickets', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('id', true);
            $table->bigInteger('user_id');
            $table->bigInteger('telegram_chat_id');
            $table->bigInteger('project_id')->nullable();
            $table->bigInteger('source_bot_id')->default(0);
            $table->bigInteger('assigned_manager_id')->nullable();
            $table->string('status', 24)->default('ai_active');
            $table->string('language', 8)->default('ru');
            $table->string('user_first_name', 128)->nullable();
            $table->string('user_username', 64)->nullable();
            $table->text('summary')->nullable();
            $table->integer('summary_message_count')->default(0);
            $table->bigInteger('last_ai_message_id')->nullable();
            $table->text('manager_cards')->nullable();
            $table->integer('handoff_attempts')->default(0);
            $table->bigInteger('handoff_next_at')->nullable();
            $table->bigInteger('handoff_delivered_at')->nullable();
            $table->string('resolved_by', 16)->nullable();
            $table->bigInteger('created_at');
            $table->bigInteger('updated_at');
            $table->bigInteger('resolved_at')->nullable();
            $table->index(['user_id', 'status'], 'gp38_t_i0');
            $table->index(['status', 'handoff_next_at'], 'gp38_t_i1');
            $table->index(['status', 'resolved_at'], 'gp38_t_i2');
        });

        Schema::create('bot_ai_support_messages', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('id', true);
            $table->bigInteger('ticket_id');
            $table->string('sender_type', 12);
            $table->bigInteger('sender_id')->nullable();
            $table->string('message_type', 16)->default('text');
            $table->longText('content')->nullable();
            $table->text('attachment_reference')->nullable();
            $table->bigInteger('telegram_message_id')->nullable();
            $table->tinyInteger('ai_processed')->default(1);
            $table->bigInteger('created_at');
            $table->index(['ticket_id', 'id'], 'gp38_m_i0');
            $table->index(['ticket_id', 'sender_type', 'ai_processed'], 'gp38_m_i1');
            $table->foreign('ticket_id', 'gp38_m_f0')->references('id')->on('bot_ai_support_tickets')->onDelete('cascade');
        });

        // A manager can switch between several tickets; this stores the one currently being answered.
        Schema::create('bot_ai_support_reply_sessions', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('manager_id')->primary();
            $table->bigInteger('ticket_id');
            $table->bigInteger('updated_at');
            $table->index('ticket_id', 'gp38_r_i0');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_ai_support_reply_sessions');
        Schema::dropIfExists('bot_ai_support_messages');
        Schema::dropIfExists('bot_ai_support_tickets');
    }
};
