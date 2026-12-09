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
            Schema::table('bot_projects', function (Blueprint $table): void {
                $table->string('name', 120)->nullable()->after('id');
                $table->bigInteger('bot_id')->nullable()->after('name');
                $table->text('username')->nullable()->change();
                $table->longText('token')->nullable()->change();
                $table->string('route', 64)->nullable()->change();
                $table->text('secret')->nullable()->change();
                $table->unique(['bot_id'], 'gp0_i1');
            });

            DB::table('bot_projects')
                ->whereNull('bot_id')
                ->whereNotNull('token')
                ->update(['bot_id' => DB::raw('id')]);
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }

    public function down(): void
    {
        Schema::disableForeignKeyConstraints();
        try {
            Schema::table('bot_projects', function (Blueprint $table): void {
                $table->dropUnique('gp0_i1');
                $table->dropColumn(['name', 'bot_id']);
            });
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }
};
