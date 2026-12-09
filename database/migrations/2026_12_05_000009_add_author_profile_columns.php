<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bot_platform_authors', function (Blueprint $table): void {
            $table->string('lang', 8)->nullable();
            $table->string('timezone', 64)->nullable();
            $table->string('email', 254)->nullable();
            $table->string('api_token_hash', 64)->nullable()->unique('gp2_i0');
            $table->string('api_token_preview', 24)->nullable();
            $table->string('input_state', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bot_platform_authors', function (Blueprint $table): void {
            $table->dropUnique('gp2_i0');
            $table->dropColumn(['lang', 'timezone', 'email', 'api_token_hash', 'api_token_preview', 'input_state']);
        });
    }
};
