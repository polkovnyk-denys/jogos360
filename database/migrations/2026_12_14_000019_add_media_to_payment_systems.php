<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        Schema::table('bot_payment_systems', function (Blueprint $table): void {
            $table->string('media_kind', 32)->nullable();
            $table->text('file_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bot_payment_systems', function (Blueprint $table): void {
            $table->dropColumn(['media_kind', 'file_id']);
        });
    }
};
