<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Withdrawal;
use App\Services\WithdrawalService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Safety net for transfer webhooks: re-checks pending withdrawals with the
 * provider. Catches missed webhooks and withdrawals whose transfer call
 * timed out (outcome unknown at the time).
 */
class ReconcileWithdrawals extends Command
{
    protected $signature = 'withdrawals:reconcile
                            {--older-than=10 : Only check withdrawals pending for at least this many minutes}
                            {--limit=100 : Maximum withdrawals to check per run}';

    protected $description = 'Re-check pending withdrawals with the payment provider and settle them.';

    public function handle(WithdrawalService $withdrawals): int
    {
        $olderThan = max(1, (int) $this->option('older-than'));

        $pending = Withdrawal::where('status', 'pending')
            ->whereNotNull('provider_ref')
            ->where('created_at', '<=', now()->subMinutes($olderThan))
            ->where(fn ($q) => $q->whereNull('last_checked_at')
                ->orWhere('last_checked_at', '<=', now()->subMinutes(10)))
            ->orderBy('created_at')
            ->limit(max(1, (int) $this->option('limit')))
            ->get();

        $results = [];

        foreach ($pending as $withdrawal) {
            try {
                $status = $withdrawals->sync($withdrawal);
                $results[$status] = ($results[$status] ?? 0) + 1;
            } catch (\Throwable $e) {
                // One unreachable lookup must not stop the batch
                $results['error'] = ($results['error'] ?? 0) + 1;
                Log::error('Withdrawal reconciliation failed', [
                    'withdrawal_id' => $withdrawal->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Pending for a day is no longer normal — make it visible
        $stale = Withdrawal::where('status', 'pending')->where('created_at', '<=', now()->subDay())->count();
        if ($stale > 0) {
            Log::critical('Withdrawals pending for over 24 hours need manual review', ['count' => $stale]);
        }

        $summary = collect($results)->map(fn ($n, $s) => "{$s}: {$n}")->implode(', ');
        $this->info("Checked {$pending->count()} withdrawals" . ($summary ? " ({$summary})" : '') . '.');

        return self::SUCCESS;
    }
}
