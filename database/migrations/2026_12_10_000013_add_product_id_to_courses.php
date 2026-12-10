<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        Schema::table('bot_courses', function (Blueprint $table): void {
            $table->bigInteger('product_id')->nullable()->after('id');
            $table->index(['store_id', 'product_id'], 'gp13_course_product');
        });
    }

    public function down(): void
    {
        Schema::table('bot_courses', function (Blueprint $table): void {
            $table->dropIndex('gp13_course_product');
            $table->dropColumn('product_id');
        });
    }
};
