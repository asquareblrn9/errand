<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * OTP hardening:
 *  - `code` now stores an HMAC-SHA256 of the code (64 hex chars), never the
 *    code itself, so a database or log leak doesn't hand out live codes;
 *  - `attempts` counts wrong guesses — a code is burned after 5.
 *
 * Unused plain-text codes still in the table can't match a hash, so they are
 * expired here; affected users just request a new code.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('verification_codes', function (Blueprint $table): void {
            $table->string('code', 64)->change();
            $table->unsignedSmallInteger('attempts')->default(0)->after('code');
        });

        DB::table('verification_codes')
            ->whereNull('used_at')
            ->update(['used_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('verification_codes', function (Blueprint $table): void {
            $table->dropColumn('attempts');
        });
        // `code` stays 64 wide: shrinking it would truncate stored hashes.
    }
};
