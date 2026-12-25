<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::table('bot_platform_plans')
            ->where('slug', 'launch')
            ->update([
                'slug' => 'free',
                'name' => 'Free',
                'updated_at' => time(),
            ]);
    }

    public function down(): void
    {
        DB::table('bot_platform_plans')
            ->where('slug', 'free')
            ->update([
                'slug' => 'launch',
                'name' => 'Launch',
                'updated_at' => time(),
            ]);
    }
};
