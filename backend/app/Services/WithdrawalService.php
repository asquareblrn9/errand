<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Withdrawal;
use Illuminate\Support\Facades\Log;

/**
 * WithdrawalService
 *
 * Drives a withdrawal to its final state from the provider's word:
 *
 *   pending ──► completed   (transfer paid out)
 *   pending ──► failed      (transfer rejected → wallet refunded)
 *   completed ─► reversed   (bank returned the money → wallet refunded)
 *
 * Webhooks and the reconciliation command both go through sync(), which
 * never trusts a webhook body: it re-reads the transfer from the provider's
 * API and applies that. A forged or replayed webhook can therefore only
 * trigger a lookup, and repeating a sync is harmless (every transition is
 * guarded on the current status).
 */
class WithdrawalService
{
    /** Provider statuses that mean "the money did not leave / came back". */
    private const PAYSTACK_FAILED = ['failed', 'abandoned', 'rejected', 'blocked', 'reversed'];

    private const FLUTTERWAVE_FAILED = ['failed'];

    public function __construct(
        private readonly WalletService $walletService,
        private readonly PaystackService $paystack,
        private readonly FlutterwaveService $flutterwave,
    ) {}

    /**
     * Webhook entry point: find the withdrawal by our transfer reference and
     * sync it.
     *
     * @return string|null The withdrawal's status after syncing, or null if
     *                     the reference isn't one of our withdrawals.
     *
     * @throws \RuntimeException if the provider can't be reached — let the
     *                           webhook fail so the provider retries it
     */
    public function syncByReference(string $provider, string $reference, ?string $providerTransferId = null): ?string
    {
        $withdrawal = Withdrawal::where('provider_ref', $reference)->first();

        if (! $withdrawal) {
            Log::warning('Transfer webhook: no withdrawal for reference', [
                'provider' => $provider,
                'reference' => $reference,
            ]);

            return null;
        }

        if ($withdrawal->provider !== $provider) {
            Log::warning('Transfer webhook: provider does not match withdrawal', [
                'withdrawal_id' => $withdrawal->id,
                'expected' => $withdrawal->provider,
                'got' => $provider,
            ]);

            return null;
        }

        if ($providerTransferId !== null && $providerTransferId !== '' && ! $withdrawal->provider_transfer_id) {
            $withdrawal->update(['provider_transfer_id' => $providerTransferId]);
        }

        return $this->sync($withdrawal);
    }

    /**
     * Ask the provider for the transfer's real status and apply it.
     *
     * @return string The withdrawal's status after syncing.
     *
     * @throws \RuntimeException if the provider can't be reached
     */
    public function sync(Withdrawal $withdrawal): string
    {
        if (in_array($withdrawal->status, ['failed', 'reversed'], true)) {
            return $withdrawal->status; // terminal — money already returned
        }

        $verified = $this->lookup($withdrawal);
        $withdrawal->update(['last_checked_at' => now()]);

        if ($verified === null) {
            return $withdrawal->status; // can't be looked up yet (see lookup())
        }

        if ($verified['amount'] > 0 && abs($verified['amount'] - (float) $withdrawal->net_amount) > 1) {
            Log::critical('Withdrawal amount differs from provider transfer', [
                'withdrawal_id' => $withdrawal->id,
                'expected' => $withdrawal->net_amount,
                'provider_amount' => $verified['amount'],
                'reference' => $withdrawal->provider_ref,
            ]);
        }

        return match ($verified['outcome']) {
            'completed' => $this->markCompleted($withdrawal),
            'failed' => $this->refund($withdrawal, $verified['reason'] ?? 'Transfer failed at provider.'),
            default => $withdrawal->status,
        };
    }

    /**
     * @return array{outcome: string, amount: float, reason: string|null}|null
     *         outcome: completed | failed | pending
     */
    private function lookup(Withdrawal $withdrawal): ?array
    {
        if ($withdrawal->provider === 'flutterwave') {
            // Flutterwave transfers are looked up by their own id, which we
            // only have if the initiation response (or a webhook) gave it.
            if (! $withdrawal->provider_transfer_id) {
                Log::warning('Withdrawal sync: Flutterwave transfer id unknown — check manually', [
                    'withdrawal_id' => $withdrawal->id,
                    'reference' => $withdrawal->provider_ref,
                ]);

                return null;
            }

            $t = $this->flutterwave->verifyTransfer((string) $withdrawal->provider_transfer_id);

            if ($t['reference'] !== '' && $t['reference'] !== $withdrawal->provider_ref) {
                throw new \RuntimeException("Flutterwave transfer {$withdrawal->provider_transfer_id} belongs to reference {$t['reference']}, not {$withdrawal->provider_ref}.");
            }

            return [
                'outcome' => match (true) {
                    $t['status'] === 'successful' => 'completed',
                    in_array($t['status'], self::FLUTTERWAVE_FAILED, true) => 'failed',
                    default => 'pending',
                },
                'amount' => $t['amount'],
                'reason' => $t['reason'],
            ];
        }

        if (! $withdrawal->provider_ref) {
            return null;
        }

        $t = $this->paystack->verifyTransfer($withdrawal->provider_ref);

        return [
            'outcome' => match (true) {
                $t['status'] === 'success' => 'completed',
                in_array($t['status'], self::PAYSTACK_FAILED, true) => 'failed',
                default => 'pending',
            },
            'amount' => $t['amount'],
            'reason' => $t['reason'] ?? "Transfer {$t['status']} at Paystack.",
        ];
    }

    private function markCompleted(Withdrawal $withdrawal): string
    {
        $updated = Withdrawal::whereKey($withdrawal->id)
            ->where('status', 'pending')
            ->update(['status' => 'completed', 'completed_at' => now()]);

        if ($updated > 0) {
            Log::info('Withdrawal completed', [
                'withdrawal_id' => $withdrawal->id,
                'reference' => $withdrawal->provider_ref,
            ]);
        }

        return (string) $withdrawal->fresh()->status;
    }

    private function refund(Withdrawal $withdrawal, string $reason): string
    {
        if ($this->walletService->reverseWithdrawal($withdrawal, $reason)) {
            Log::warning('Withdrawal returned to wallet', [
                'withdrawal_id' => $withdrawal->id,
                'status' => $withdrawal->status,
                'reference' => $withdrawal->provider_ref,
                'reason' => $reason,
            ]);

            $this->notifyReturned($withdrawal);
        }

        return (string) $withdrawal->fresh()->status;
    }

    private function notifyReturned(Withdrawal $withdrawal): void
    {
        try {
            app(FcmService::class)->notifyUser(
                userId: $withdrawal->user_id,
                title: 'Withdrawal returned',
                body: '₦' . number_format((float) $withdrawal->amount) . ' could not be sent to your bank and is back in your wallet.',
                data: ['type' => 'withdrawal_returned', 'withdrawal_id' => $withdrawal->id],
            );
        } catch (\Throwable $e) {
            Log::error('Withdrawal return notification failed', [
                'withdrawal_id' => $withdrawal->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
