<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bot_subscribers', function (Blueprint $table): void {
            $table->string('timezone', 64)->nullable();
            $table->string('email', 254)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bot_subscribers', function (Blueprint $table): void {
            $table->dropColumn(['timezone', 'email']);
        });
    }
};
