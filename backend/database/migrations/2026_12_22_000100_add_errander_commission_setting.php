<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Two-sided fee model (see App\Services\FeeService):
 *  - platform_commission_pct  requester fee, % of goods + service (existing)
 *  - errander_commission_pct  errander commission, % of the service fee only (new)
 *
 * The errander rate used to be read from an unseeded 'platform_fee_pct' key
 * that admins could not edit; carry its value over if someone added it.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        $legacy = DB::table('platform_settings')->where('key', 'platform_fee_pct')->value('value');

        DB::table('platform_settings')->updateOrInsert(
            ['key' => 'errander_commission_pct'],
            [
                'value' => $legacy ?? '10',
                'type' => 'float',
                'group' => 'commission',
                'label' => 'Errander Commission (%)',
                'description' => 'Taken from the errander\'s service fee only. Goods are always reimbursed in full.',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        );

        DB::table('platform_settings')->where('key', 'platform_commission_pct')->update([
            'label' => 'Requester Fee (%)',
            'description' => 'Added on top of goods + service fee and paid by the requester.',
            'updated_at' => $now,
        ]);

        Cache::forget('setting:errander_commission_pct');
        Cache::forget('setting:platform_commission_pct');
        Cache::forget('settings:commission');
    }

    public function down(): void
    {
        DB::table('platform_settings')->where('key', 'errander_commission_pct')->delete();

        Cache::forget('setting:errander_commission_pct');
        Cache::forget('settings:commission');
    }
};
