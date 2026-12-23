<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\EscrowTransaction;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * EscrowService
 *
 * The ONLY place that moves money out of escrow. Every release, refund and
 * dispute split goes through settle(), which:
 *
 *  - works per payment, not per wallet: a wallet-paid errand settles its own
 *    locked funds; a card-paid errand never touches the requester's locked
 *    balance (which may belong to a different errand);
 *  - refunds card payments as a wallet credit (the platform holds the money),
 *    and wallet payments by unlocking the funds they locked;
 *  - runs exactly once per bid: the held escrow row is locked and flipped in
 *    the same transaction, so a second caller (scheduler overlap, double
 *    click, concurrent admin action) finds nothing held and no-ops.
 */
class EscrowService
{
    public function __construct(
        private readonly WalletService $walletService,
    ) {}

    /**
     * Settle the held escrow for a bid.
     *
     * The payment amount is split three ways:
     *   $refundAmount              → back to the requester
     *   $erranderPayout            → credited to the errander
     *   amount - refund - payout   → platform fee (stays with the platform)
     *
     * @param  string  $trigger        Stored as escrow release_trigger (max 20 chars)
     * @param  string  $refSuffix      Unique per settlement; ledger references
     *                                 become REFUND-/SETTLE-/PAYOUT-{suffix}
     * @param  string|null  $paymentStatus  New payment status, e.g. 'refunded'
     * @param  array  $context  Extra settlement detail (e.g. FeeService::erranderSettlement())
     *                          recorded on the escrow row and the payout transaction
     * @return bool  False if nothing was held (already settled) — not an error.
     *
     * @throws \InvalidArgumentException on an impossible split
     * @throws \RuntimeException on ledger inconsistency (held escrow without a
     *                           successful payment, or missing wallet lock)
     */
    public function settle(
        string $bidId,
        float $refundAmount,
        float $erranderPayout,
        string $trigger,
        string $refSuffix,
        ?string $paymentStatus = null,
        array $context = [],
    ): bool {
        return DB::transaction(function () use ($bidId, $refundAmount, $erranderPayout, $trigger, $refSuffix, $paymentStatus, $context): bool {
            // Lock order: escrow → payment → wallets. Keep it the same
            // everywhere to avoid deadlocks.
            $escrow = EscrowTransaction::where('bid_id', $bidId)
                ->where('status', 'held')
                ->lockForUpdate()
                ->first();

            if (! $escrow) {
                return false; // Already settled (or never held) — idempotent no-op
            }

            /** @var Payment|null $payment */
            $payment = Payment::where('bid_id', $bidId)
                ->where('status', 'successful')
                ->lockForUpdate()
                ->first();

            if (! $payment) {
                throw new \RuntimeException("Escrow {$escrow->id} is held but bid {$bidId} has no successful payment.");
            }

            $amount = round((float) $payment->amount, 2);
            $refundAmount = round($refundAmount, 2);
            $erranderPayout = round($erranderPayout, 2);
            $leavingRequester = round($amount - $refundAmount, 2);

            if ($refundAmount < 0 || $erranderPayout < 0 || $leavingRequester < -0.001
                || $erranderPayout > $leavingRequester + 0.001) {
                throw new \InvalidArgumentException(
                    "Invalid escrow split for bid {$bidId}: amount {$amount}, refund {$refundAmount}, payout {$erranderPayout}."
                );
            }

            $requester = User::findOrFail($payment->user_id);
            $requesterWallet = $this->walletService->getOrCreateWallet($requester);

            if ($this->isWalletPayment($payment)) {
                // The requester's own funds are locked for this payment:
                // return the refund share, remove the rest from their wallet.
                if ($refundAmount > 0) {
                    $this->walletService->unlock($requesterWallet, $refundAmount, 'REFUND-' . $refSuffix);
                }
                if ($leavingRequester > 0) {
                    $this->walletService->consumeEscrow($requesterWallet, $leavingRequester, 'SETTLE-' . $refSuffix);
                }
            } elseif ($refundAmount > 0) {
                // Card payment: the platform holds the money — refund it as a
                // wallet credit. Nothing was locked in the requester's wallet.
                $this->walletService->creditRefund($requesterWallet, $refundAmount, 'REFUND-' . $refSuffix);
            }

            // What stayed with the platform: the single figure revenue
            // reporting reads, so it never has to re-derive fees.
            $settlement = array_merge($context, [
                'method' => $this->isWalletPayment($payment) ? 'wallet' : 'card',
                'amount' => $amount,
                'refund' => $refundAmount,
                'errander_payout' => $erranderPayout,
                'platform_fee' => round($leavingRequester - $erranderPayout, 2),
                'trigger' => $trigger,
                'settled_at' => now()->toISOString(),
            ]);

            if ($erranderPayout > 0) {
                $errander = User::findOrFail($escrow->errander_id);
                $this->walletService->creditPayout(
                    $this->walletService->getOrCreateWallet($errander),
                    $erranderPayout,
                    'PAYOUT-' . $refSuffix,
                    ['bid_id' => $bidId, 'settlement' => $settlement],
                );
            }

            $newStatus = $leavingRequester <= 0 ? 'refunded' : 'released';
            EscrowTransaction::where('bid_id', $bidId)
                ->where('status', 'held')
                ->get()
                ->each(fn (EscrowTransaction $row) => $row->update([
                    'status' => $newStatus,
                    'released_at' => now(),
                    'release_trigger' => substr($trigger, 0, 20),
                    'breakdown' => array_merge($row->breakdown ?? [], ['settlement' => $settlement]),
                ]));

            if ($paymentStatus !== null) {
                $payment->update(['status' => $paymentStatus]);
            }

            Log::info('Escrow settled', ['bid_id' => $bidId, 'payment_id' => $payment->id] + $settlement);

            return true;
        });
    }

    /** Full refund of the payment to the requester. */
    public function refundInFull(string $bidId, string $trigger, string $refSuffix): bool
    {
        $amount = (float) (Payment::where('bid_id', $bidId)->where('status', 'successful')->value('amount') ?? 0);

        if ($amount <= 0) {
            return false;
        }

        return $this->settle($bidId, $amount, 0, $trigger, $refSuffix, 'refunded');
    }

    private function isWalletPayment(Payment $payment): bool
    {
        return $payment->payment_method === 'wallet' || $payment->provider === 'wallet';
    }
}
