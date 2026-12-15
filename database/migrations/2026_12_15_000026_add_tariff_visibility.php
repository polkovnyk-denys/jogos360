<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        Schema::table('bot_tariffs', function (Blueprint $table): void {
            $table->string('visibility', 24)->default('all');
            $table->string('visibility_tag', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bot_tariffs', function (Blueprint $table): void {
            $table->dropColumn(['visibility', 'visibility_tag']);
        });
    }
};
