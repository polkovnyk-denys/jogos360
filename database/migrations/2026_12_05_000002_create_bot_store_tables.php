<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bot_courses', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('id');
            $table->text('title');
            $table->text('description');
            $table->integer('stars');
            $table->integer('days');
            $table->integer('published')->default(0);
            $table->primary(['store_id', 'id'], 'gb0_pk');
            $table->foreign(['store_id'], 'gb0_f0')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_muted_users', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('user_id');
            $table->primary(['store_id', 'user_id'], 'gb1_pk');
            $table->foreign(['store_id'], 'gb1_f0')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_admin_sessions', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('user_id');
            $table->longText('data');
            $table->primary(['store_id', 'user_id'], 'gb2_pk');
            $table->foreign(['store_id'], 'gb2_f0')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_processed_updates', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('id');
            $table->bigInteger('received_at');
            $table->primary(['store_id', 'id'], 'gb3_pk');
            $table->foreign(['store_id'], 'gb3_f0')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_bot_settings', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->string('name', 100);
            $table->longText('value');
            $table->primary(['store_id', 'name'], 'gb4_pk');
            $table->foreign(['store_id'], 'gb4_f0')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_subscribers', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('user_id');
            $table->text('lang')->nullable();
            $table->bigInteger('started_at')->nullable();
            $table->text('pending_start')->nullable();
            $table->primary(['store_id', 'user_id'], 'gb5_pk');
            $table->foreign(['store_id'], 'gb5_f0')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_automation_rules', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('id');
            $table->string('event', 24);
            $table->bigInteger('course_id');
            $table->integer('delay_minutes');
            $table->text('kind');
            $table->longText('value');
            $table->text('locale')->default('*');
            $table->integer('enabled')->default(1);
            $table->primary(['store_id', 'id'], 'gb6_pk');
            $table->index(['store_id', 'event', 'course_id', 'enabled'], 'gb6_i0');
            $table->foreign(['store_id'], 'gb6_f0')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_subscriber_tags', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('user_id');
            $table->string('tag', 64);
            $table->primary(['store_id', 'user_id', 'tag'], 'gb7_pk');
            $table->foreign(['store_id'], 'gb7_f0')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_expired_access', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('user_id');
            $table->bigInteger('course_id');
            $table->bigInteger('expired_at');
            $table->primary(['store_id', 'user_id', 'course_id', 'expired_at'], 'gb8_pk');
            $table->foreign(['store_id'], 'gb8_f0')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_managed_chats', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('chat_id');
            $table->string('invite', 191);
            $table->primary(['store_id', 'chat_id'], 'gb9_pk');
            $table->unique(['store_id', 'invite'], 'gb9_i0');
            $table->foreign(['store_id'], 'gb9_f0')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_managed_access', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('user_id');
            $table->bigInteger('chat_id');
            $table->bigInteger('course_id');
            $table->primary(['store_id', 'user_id', 'chat_id', 'course_id'], 'gb10_pk');
            $table->foreign(['store_id'], 'gb10_f0')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_managed_members', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('user_id');
            $table->bigInteger('chat_id');
            $table->string('state', 24);
            $table->primary(['store_id', 'user_id', 'chat_id'], 'gb11_pk');
            $table->foreign(['store_id'], 'gb11_f0')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_support_agents', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('user_id');
            $table->primary(['store_id', 'user_id'], 'gb12_pk');
            $table->foreign(['store_id'], 'gb12_f0')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_support_contacts', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('user_id');
            $table->primary(['store_id', 'user_id'], 'gb13_pk');
            $table->foreign(['store_id'], 'gb13_f0')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_support_tickets', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('id');
            $table->bigInteger('user_id');
            $table->bigInteger('updated_at');
            $table->text('last_side')->default('customer');
            $table->bigInteger('closed_at')->nullable();
            $table->primary(['store_id', 'id'], 'gb14_pk');
            $table->index(['store_id', 'user_id', 'updated_at', 'id'], 'gb14_i0');
            $table->foreign(['store_id'], 'gb14_f0')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_support_composers', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('user_id');
            $table->bigInteger('ticket_id');
            $table->text('side');
            $table->primary(['store_id', 'user_id'], 'gb15_pk');
            $table->foreign(['store_id'], 'gb15_f0')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_external_providers', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->string('provider', 32);
            $table->longText('credentials');
            $table->integer('enabled');
            $table->primary(['store_id', 'provider'], 'gb16_pk');
            $table->foreign(['store_id'], 'gb16_f0')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_external_tochka_oauth', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('id');
            $table->text('state_hash');
            $table->text('customer_code');
            $table->text('merchant_id');
            $table->bigInteger('expires_at');
            $table->primary(['store_id', 'id'], 'gb17_pk');
            $table->foreign(['store_id'], 'gb17_f0')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_lessons', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('id');
            $table->bigInteger('course_id');
            $table->text('title');
            $table->integer('delay_days');
            $table->text('kind');
            $table->text('file_id')->nullable();
            $table->longText('body');
            $table->primary(['store_id', 'id'], 'gb18_pk');
            $table->index(['store_id', 'course_id', 'delay_days', 'id'], 'gb18_i0');
            $table->foreign(['store_id', 'course_id'], 'gb18_f0')->references(['store_id', 'id'])->on('bot_courses');
            $table->foreign(['store_id'], 'gb18_f1')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_enrollments', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('user_id');
            $table->bigInteger('course_id');
            $table->bigInteger('started_at');
            $table->primary(['store_id', 'user_id', 'course_id'], 'gb19_pk');
            $table->foreign(['store_id', 'course_id'], 'gb19_f0')->references(['store_id', 'id'])->on('bot_courses');
            $table->foreign(['store_id'], 'gb19_f1')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_orders', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->string('payload', 64);
            $table->bigInteger('user_id');
            $table->bigInteger('course_id');
            $table->integer('stars');
            $table->integer('days');
            $table->bigInteger('issued_at');
            $table->text('checkout_id')->nullable();
            $table->bigInteger('checkout_at')->nullable();
            $table->primary(['store_id', 'payload'], 'gb20_pk');
            $table->index(['store_id', 'user_id', 'course_id', 'checkout_at'], 'gb20_i0');
            $table->foreign(['store_id', 'course_id'], 'gb20_f0')->references(['store_id', 'id'])->on('bot_courses');
            $table->foreign(['store_id'], 'gb20_f1')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_automation_jobs', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('id');
            $table->bigInteger('rule_id');
            $table->string('event_key', 192);
            $table->bigInteger('user_id');
            $table->bigInteger('course_id');
            $table->text('kind');
            $table->longText('value');
            $table->text('locale');
            $table->bigInteger('due_at');
            $table->integer('attempts')->default(0);
            $table->string('state', 24)->default('pending');
            $table->primary(['store_id', 'id'], 'gb21_pk');
            $table->unique(['store_id', 'rule_id', 'event_key', 'user_id'], 'gb21_i0');
            $table->index(['store_id', 'state', 'due_at', 'id'], 'gb21_i1');
            $table->foreign(['store_id', 'rule_id'], 'gb21_f0')->references(['store_id', 'id'])->on('bot_automation_rules');
            $table->foreign(['store_id'], 'gb21_f1')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_support_messages', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('id');
            $table->bigInteger('ticket_id');
            $table->bigInteger('sender_id');
            $table->text('side');
            $table->text('kind');
            $table->text('file_id')->nullable();
            $table->longText('body');
            $table->bigInteger('sent_at');
            $table->primary(['store_id', 'id'], 'gb22_pk');
            $table->index(['store_id', 'ticket_id', 'id'], 'gb22_i0');
            $table->foreign(['store_id', 'ticket_id'], 'gb22_f0')->references(['store_id', 'id'])->on('bot_support_tickets');
            $table->foreign(['store_id'], 'gb22_f1')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_external_prices', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('course_id');
            $table->integer('cents');
            $table->primary(['store_id', 'course_id'], 'gb23_pk');
            $table->foreign(['store_id', 'course_id'], 'gb23_f0')->references(['store_id', 'id'])->on('bot_courses');
            $table->foreign(['store_id'], 'gb23_f1')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_external_local_prices', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('course_id');
            $table->string('currency', 12);
            $table->integer('cents');
            $table->primary(['store_id', 'course_id', 'currency'], 'gb24_pk');
            $table->foreign(['store_id', 'course_id'], 'gb24_f0')->references(['store_id', 'id'])->on('bot_courses');
            $table->foreign(['store_id'], 'gb24_f1')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_external_course_products', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('course_id');
            $table->string('provider', 32);
            $table->text('product');
            $table->primary(['store_id', 'course_id', 'provider'], 'gb25_pk');
            $table->foreign(['store_id', 'course_id'], 'gb25_f0')->references(['store_id', 'id'])->on('bot_courses');
            $table->foreign(['store_id'], 'gb25_f1')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_external_orders', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('id');
            $table->string('reference', 64);
            $table->string('claim_hash', 64);
            $table->bigInteger('course_id');
            $table->text('course_title');
            $table->integer('days');
            $table->integer('cents');
            $table->string('provider', 32);
            $table->string('gateway_id', 192)->nullable();
            $table->text('gateway_payment')->nullable();
            $table->string('state', 24)->default('pending');
            $table->bigInteger('created_at');
            $table->bigInteger('paid_at')->nullable();
            $table->bigInteger('claimed_by')->nullable();
            $table->bigInteger('claimed_at')->nullable();
            $table->primary(['store_id', 'id'], 'gb26_pk');
            $table->unique(['store_id', 'reference'], 'gb26_i0');
            $table->unique(['store_id', 'claim_hash'], 'gb26_i1');
            $table->unique(['store_id', 'provider', 'gateway_id'], 'gb26_i2');
            $table->index(['store_id', 'course_id', 'id'], 'gb26_i3');
            $table->foreign(['store_id', 'course_id'], 'gb26_f0')->references(['store_id', 'id'])->on('bot_courses');
            $table->foreign(['store_id'], 'gb26_f1')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_payments', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('id');
            $table->string('payload', 64);
            $table->string('charge', 192);
            $table->bigInteger('paid_at');
            $table->bigInteger('refunded_at')->nullable();
            $table->primary(['store_id', 'id'], 'gb27_pk');
            $table->unique(['store_id', 'charge'], 'gb27_i0');
            $table->index(['store_id', 'payload'], 'gb27_i1');
            $table->foreign(['store_id', 'payload'], 'gb27_f0')->references(['store_id', 'payload'])->on('bot_orders');
            $table->foreign(['store_id'], 'gb27_f1')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_access_grants', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('user_id');
            $table->bigInteger('course_id');
            $table->string('source', 192);
            $table->bigInteger('expires_at')->nullable();
            $table->primary(['store_id', 'user_id', 'course_id', 'source'], 'gb28_pk');
            $table->foreign(['store_id', 'user_id', 'course_id'], 'gb28_f0')->references(['store_id', 'user_id', 'course_id'])->on('bot_enrollments');
            $table->foreign(['store_id'], 'gb28_f1')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_progress', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('user_id');
            $table->bigInteger('lesson_id');
            $table->primary(['store_id', 'user_id', 'lesson_id'], 'gb29_pk');
            $table->foreign(['store_id', 'lesson_id'], 'gb29_f0')->references(['store_id', 'id'])->on('bot_lessons');
            $table->foreign(['store_id'], 'gb29_f1')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_notifications', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('user_id');
            $table->bigInteger('lesson_id');
            $table->primary(['store_id', 'user_id', 'lesson_id'], 'gb30_pk');
            $table->foreign(['store_id', 'lesson_id'], 'gb30_f0')->references(['store_id', 'id'])->on('bot_lessons');
            $table->foreign(['store_id'], 'gb30_f1')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_support_deliveries', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('id');
            $table->bigInteger('message_id');
            $table->bigInteger('user_id');
            $table->string('state', 24)->default('pending');
            $table->bigInteger('due_at');
            $table->integer('attempts')->default(0);
            $table->primary(['store_id', 'id'], 'gb31_pk');
            $table->unique(['store_id', 'message_id', 'user_id'], 'gb31_i0');
            $table->index(['store_id', 'state', 'due_at', 'id'], 'gb31_i1');
            $table->foreign(['store_id', 'message_id'], 'gb31_f0')->references(['store_id', 'id'])->on('bot_support_messages');
            $table->foreign(['store_id'], 'gb31_f1')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_external_transfer_proofs', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('order_id');
            $table->string('transfer_reference', 120);
            $table->primary(['store_id', 'order_id'], 'gb32_pk');
            $table->unique(['store_id', 'transfer_reference'], 'gb32_i0');
            $table->foreign(['store_id', 'order_id'], 'gb32_f0')->references(['store_id', 'id'])->on('bot_external_orders');
            $table->foreign(['store_id'], 'gb32_f1')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_external_order_context', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('order_id');
            $table->string('currency', 12);
            $table->longText('manual_instructions')->nullable();
            $table->primary(['store_id', 'order_id'], 'gb33_pk');
            $table->foreign(['store_id', 'order_id'], 'gb33_f0')->references(['store_id', 'id'])->on('bot_external_orders');
            $table->foreign(['store_id'], 'gb33_f1')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_external_provider_payments', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('order_id');
            $table->string('provider', 32);
            $table->string('transaction_id', 192);
            $table->primary(['store_id', 'order_id'], 'gb34_pk');
            $table->unique(['store_id', 'provider', 'transaction_id'], 'gb34_i0');
            $table->foreign(['store_id', 'order_id'], 'gb34_f0')->references(['store_id', 'id'])->on('bot_external_orders');
            $table->foreign(['store_id'], 'gb34_f1')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_external_order_products', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('order_id');
            $table->text('product');
            $table->primary(['store_id', 'order_id'], 'gb35_pk');
            $table->foreign(['store_id', 'order_id'], 'gb35_f0')->references(['store_id', 'id'])->on('bot_external_orders');
            $table->foreign(['store_id'], 'gb35_f1')->references(['id'])->on('bot_stores');
        });

        Schema::create('bot_external_tochka_checks', function (Blueprint $table): void {
            $table->collation('utf8mb4_bin');
            $table->bigInteger('store_id');
            $table->bigInteger('order_id');
            $table->bigInteger('checked_at');
            $table->primary(['store_id', 'order_id'], 'gb36_pk');
            $table->foreign(['store_id', 'order_id'], 'gb36_f0')->references(['store_id', 'id'])->on('bot_external_orders');
            $table->foreign(['store_id'], 'gb36_f1')->references(['id'])->on('bot_stores');
        });

        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement('CREATE UNIQUE INDEX bot_open_ticket ON bot_support_tickets (store_id, user_id) WHERE closed_at IS NULL');
        } else {
            Schema::table('bot_support_tickets', function (Blueprint $table): void {
                $table->bigInteger('open_user_id')->nullable()->virtualAs('CASE WHEN closed_at IS NULL THEN user_id ELSE NULL END');
                $table->unique(['store_id', 'open_user_id'], 'bot_open_ticket');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_external_tochka_checks');
        Schema::dropIfExists('bot_external_order_products');
        Schema::dropIfExists('bot_external_provider_payments');
        Schema::dropIfExists('bot_external_order_context');
        Schema::dropIfExists('bot_external_transfer_proofs');
        Schema::dropIfExists('bot_support_deliveries');
        Schema::dropIfExists('bot_notifications');
        Schema::dropIfExists('bot_progress');
        Schema::dropIfExists('bot_access_grants');
        Schema::dropIfExists('bot_payments');
        Schema::dropIfExists('bot_external_orders');
        Schema::dropIfExists('bot_external_course_products');
        Schema::dropIfExists('bot_external_local_prices');
        Schema::dropIfExists('bot_external_prices');
        Schema::dropIfExists('bot_support_messages');
        Schema::dropIfExists('bot_automation_jobs');
        Schema::dropIfExists('bot_orders');
        Schema::dropIfExists('bot_enrollments');
        Schema::dropIfExists('bot_lessons');
        Schema::dropIfExists('bot_external_tochka_oauth');
        Schema::dropIfExists('bot_external_providers');
        Schema::dropIfExists('bot_support_composers');
        Schema::dropIfExists('bot_support_tickets');
        Schema::dropIfExists('bot_support_contacts');
        Schema::dropIfExists('bot_support_agents');
        Schema::dropIfExists('bot_managed_members');
        Schema::dropIfExists('bot_managed_access');
        Schema::dropIfExists('bot_managed_chats');
        Schema::dropIfExists('bot_expired_access');
        Schema::dropIfExists('bot_subscriber_tags');
        Schema::dropIfExists('bot_automation_rules');
        Schema::dropIfExists('bot_subscribers');
        Schema::dropIfExists('bot_bot_settings');
        Schema::dropIfExists('bot_processed_updates');
        Schema::dropIfExists('bot_admin_sessions');
        Schema::dropIfExists('bot_muted_users');
        Schema::dropIfExists('bot_courses');
    }
};
