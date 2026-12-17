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
            $table->string('public_id', 32)->nullable()->after('id');
            $table->bigInteger('chat_id')->nullable()->after('days');
            $table->string('chat_type', 24)->nullable()->after('chat_id');
        });
    }

    public function down(): void
    {
        Schema::table('bot_courses', function (Blueprint $table): void {
            $table->dropColumn(['public_id', 'chat_id', 'chat_type']);
        });
    }
};
