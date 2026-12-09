<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        Schema::disableForeignKeyConstraints();
        try {
            Schema::create('bot_products', function (Blueprint $table): void {
                $table->collation('utf8mb4_bin');
                $table->bigInteger('store_id');
                $table->bigInteger('id');
                $table->string('public_id', 32);
                $table->text('title');
                $table->longText('description')->nullable();
                $table->string('media_kind', 24)->nullable();
                $table->text('file_id')->nullable();
                $table->integer('published')->default(0);
                $table->bigInteger('created_at');
                $table->primary(['store_id', 'id'], 'gp12_pk');
                $table->unique(['store_id', 'public_id'], 'gp12_i0');
                $table->foreign(['store_id'], 'gp12_f0')->references(['id'])->on('bot_stores');
            });

            Schema::create('bot_product_resources', function (Blueprint $table): void {
                $table->collation('utf8mb4_bin');
                $table->bigInteger('store_id');
                $table->bigInteger('product_id');
                $table->bigInteger('course_id');
                $table->primary(['store_id', 'product_id', 'course_id'], 'gp13_pk');
                $table->foreign(['store_id', 'product_id'], 'gp13_f0')->references(['store_id', 'id'])->on('bot_products')->onDelete('cascade');
                $table->foreign(['store_id', 'course_id'], 'gp13_f1')->references(['store_id', 'id'])->on('bot_courses')->onDelete('cascade');
                $table->foreign(['store_id'], 'gp13_f2')->references(['id'])->on('bot_stores');
            });

            Schema::create('bot_tariff_folders', function (Blueprint $table): void {
                $table->collation('utf8mb4_bin');
                $table->bigInteger('store_id');
                $table->bigInteger('id');
                $table->bigInteger('product_id');
                $table->text('title');
                $table->integer('sort_order')->default(0);
                $table->primary(['store_id', 'id'], 'gp14_pk');
                $table->index(['store_id', 'product_id', 'id'], 'gp14_i0');
                $table->foreign(['store_id', 'product_id'], 'gp14_f0')->references(['store_id', 'id'])->on('bot_products')->onDelete('cascade');
                $table->foreign(['store_id'], 'gp14_f1')->references(['id'])->on('bot_stores');
            });

            Schema::create('bot_tariffs', function (Blueprint $table): void {
                $table->collation('utf8mb4_bin');
                $table->bigInteger('store_id');
                $table->bigInteger('id');
                $table->bigInteger('product_id');
                $table->bigInteger('folder_id')->nullable();
                $table->string('kind', 16)->default('regular');
                $table->text('title');
                $table->string('currency', 12)->default('XTR');
                $table->integer('amount')->default(0);
                $table->integer('days')->default(0);
                $table->integer('trial_days')->default(0);
                $table->integer('trial_amount')->default(0);
                $table->integer('enabled')->default(1);
                $table->integer('sort_order')->default(0);
                $table->bigInteger('created_at');
                $table->primary(['store_id', 'id'], 'gp15_pk');
                $table->index(['store_id', 'product_id', 'folder_id', 'id'], 'gp15_i0');
                $table->foreign(['store_id', 'product_id'], 'gp15_f0')->references(['store_id', 'id'])->on('bot_products')->onDelete('cascade');
                $table->foreign(['store_id'], 'gp15_f1')->references(['id'])->on('bot_stores');
            });

            Schema::create('bot_external_tariff_products', function (Blueprint $table): void {
                $table->collation('utf8mb4_bin');
                $table->bigInteger('store_id');
                $table->bigInteger('tariff_id');
                $table->string('provider', 32);
                $table->text('product');
                $table->primary(['store_id', 'tariff_id', 'provider'], 'gp16_pk');
                $table->foreign(['store_id', 'tariff_id'], 'gp16_f0')->references(['store_id', 'id'])->on('bot_tariffs')->onDelete('cascade');
                $table->foreign(['store_id'], 'gp16_f1')->references(['id'])->on('bot_stores');
            });

            Schema::create('bot_product_notifications', function (Blueprint $table): void {
                $table->collation('utf8mb4_bin');
                $table->bigInteger('store_id');
                $table->bigInteger('id');
                $table->bigInteger('product_id');
                $table->string('trigger_type', 24);
                $table->integer('offset_days')->default(0);
                $table->text('title');
                $table->string('kind', 24)->default('text');
                $table->text('file_id')->nullable();
                $table->longText('body');
                $table->integer('enabled')->default(1);
                $table->integer('is_default')->default(0);
                $table->primary(['store_id', 'id'], 'gp17_pk');
                $table->index(['store_id', 'product_id', 'enabled'], 'gp17_i0');
                $table->foreign(['store_id', 'product_id'], 'gp17_f0')->references(['store_id', 'id'])->on('bot_products')->onDelete('cascade');
                $table->foreign(['store_id'], 'gp17_f1')->references(['id'])->on('bot_stores');
            });

            Schema::create('bot_product_subscriptions', function (Blueprint $table): void {
                $table->collation('utf8mb4_bin');
                $table->bigInteger('store_id');
                $table->bigInteger('id');
                $table->bigInteger('user_id');
                $table->bigInteger('product_id');
                $table->bigInteger('tariff_id')->nullable();
                $table->string('source', 192);
                $table->bigInteger('started_at');
                $table->bigInteger('expires_at')->nullable();
                $table->integer('revoked')->default(0);
                $table->primary(['store_id', 'id'], 'gp18_pk');
                $table->index(['store_id', 'user_id', 'product_id', 'expires_at'], 'gp18_i0');
                $table->index(['store_id', 'product_id', 'expires_at'], 'gp18_i1');
                $table->foreign(['store_id', 'product_id'], 'gp18_f0')->references(['store_id', 'id'])->on('bot_products')->onDelete('cascade');
                $table->foreign(['store_id'], 'gp18_f1')->references(['id'])->on('bot_stores');
            });

            Schema::create('bot_product_notification_logs', function (Blueprint $table): void {
                $table->collation('utf8mb4_bin');
                $table->bigInteger('store_id');
                $table->bigInteger('notification_id');
                $table->bigInteger('user_id');
                $table->bigInteger('target_at');
                $table->bigInteger('sent_at');
                $table->primary(['store_id', 'notification_id', 'user_id', 'target_at'], 'gp19_pk');
                $table->foreign(['store_id', 'notification_id'], 'gp19_f0')->references(['store_id', 'id'])->on('bot_product_notifications')->onDelete('cascade');
                $table->foreign(['store_id'], 'gp19_f1')->references(['id'])->on('bot_stores');
            });

            $this->dropCourseForeign('bot_orders', 'gb20_f0');
            $this->dropCourseForeign('bot_external_orders', 'gb26_f0');
            $this->dropCourseForeign('bot_gifts', 'gc4_f0');

            Schema::table('bot_orders', function (Blueprint $table): void {
                $table->bigInteger('product_id')->nullable()->after('course_id');
                $table->bigInteger('tariff_id')->nullable()->after('product_id');
            });

            Schema::table('bot_external_orders', function (Blueprint $table): void {
                $table->bigInteger('product_id')->nullable()->after('course_id');
                $table->bigInteger('tariff_id')->nullable()->after('product_id');
                $table->text('tariff_title')->nullable()->after('course_title');
            });

            Schema::table('bot_gifts', function (Blueprint $table): void {
                $table->bigInteger('product_id')->nullable()->after('course_id');
                $table->bigInteger('tariff_id')->nullable()->after('product_id');
            });

            Schema::table('bot_promo_codes', function (Blueprint $table): void {
                $table->bigInteger('product_id')->default(0)->after('course_id');
            });

            Schema::table('bot_utm_links', function (Blueprint $table): void {
                $table->bigInteger('product_id')->default(0)->after('course_id');
            });
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }

    public function down(): void
    {
        Schema::disableForeignKeyConstraints();
        try {
            Schema::table('bot_utm_links', fn (Blueprint $table) => $table->dropColumn('product_id'));
            Schema::table('bot_promo_codes', fn (Blueprint $table) => $table->dropColumn('product_id'));
            Schema::table('bot_gifts', fn (Blueprint $table) => $table->dropColumn(['product_id', 'tariff_id']));
            Schema::table('bot_external_orders', fn (Blueprint $table) => $table->dropColumn(['product_id', 'tariff_id', 'tariff_title']));
            Schema::table('bot_orders', fn (Blueprint $table) => $table->dropColumn(['product_id', 'tariff_id']));
            Schema::dropIfExists('bot_product_notification_logs');
            Schema::dropIfExists('bot_product_subscriptions');
            Schema::dropIfExists('bot_product_notifications');
            Schema::dropIfExists('bot_external_tariff_products');
            Schema::dropIfExists('bot_tariffs');
            Schema::dropIfExists('bot_tariff_folders');
            Schema::dropIfExists('bot_product_resources');
            Schema::dropIfExists('bot_products');
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }

    private function dropCourseForeign(string $tableName, string $foreignName): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropForeign(['store_id', 'course_id']);
            });

            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($foreignName): void {
            $table->dropForeign($foreignName);
        });
    }
};
