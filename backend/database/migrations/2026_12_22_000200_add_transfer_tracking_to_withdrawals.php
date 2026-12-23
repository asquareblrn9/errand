<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Track withdrawal transfers through to their final state:
 *  - provider_transfer_id: Flutterwave transfer id / Paystack transfer_code,
 *    needed to look a transfer up with the provider;
 *  - failure_reason / failed_at / reversed_at: why and when money came back;
 *  - last_checked_at: reconciliation bookkeeping.
 *
 * provider_ref (our TRF- reference) becomes unique so one transfer can only
 * ever map to one withdrawal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('withdrawals', function (Blueprint $table): void {
            $table->string('provider_transfer_id', 100)->nullable()->after('provider_ref');
            $table->string('failure_reason', 500)->nullable()->after('status');
            $table->timestamp('failed_at')->nullable()->after('completed_at');
            $table->timestamp('reversed_at')->nullable()->after('failed_at');
            $table->timestamp('last_checked_at')->nullable()->after('reversed_at');

            $table->unique('provider_ref');
        });
    }

    public function down(): void
    {
        Schema::table('withdrawals', function (Blueprint $table): void {
            $table->dropUnique(['provider_ref']);
            $table->dropColumn(['provider_transfer_id', 'failure_reason', 'failed_at', 'reversed_at', 'last_checked_at']);
        });
    }
};
