<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Only rename if the admin hasn't already customised the name.
        DB::table('platform_settings')
            ->where('key', 'platform_name')
            ->where('value', 'Errand Boy')
            ->update(['value' => 'Olujise', 'updated_at' => now()]);

        Cache::forget('setting:platform_name');
        Cache::forget('settings:general');
    }

    public function down(): void
    {
        DB::table('platform_settings')
            ->where('key', 'platform_name')
            ->where('value', 'Olujise')
            ->update(['value' => 'Errand Boy', 'updated_at' => now()]);

        Cache::forget('setting:platform_name');
        Cache::forget('settings:general');
    }
};
