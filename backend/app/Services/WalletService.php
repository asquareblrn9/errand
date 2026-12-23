<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\WalletTransactionType;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * WalletService
 *
 * Every balance change follows the same pattern:
 *   1. open a transaction,
 *   2. re-read the wallet row WITH a row lock (SELECT ... FOR UPDATE),
 *   3. check the balance against the locked row,
 *   4. write the new balance + ledger entry.
 *
 * Reading the balance without the lock and writing it back later lets two
 * concurrent requests both pass the balance check (double spend), so never
 * use the caller's in-memory Wallet for a balance decision.
 *
 * Invariants (also enforced by DB check constraints on Postgres/MySQL):
 *   balance >= 0, locked_balance >= 0, locked_balance <= balance.
 */
class WalletService
{
    /**
     * Get or create a wallet for the user.
     *
     * firstOrCreate() falls back to a savepointed insert-or-select, so two
     * concurrent first accesses cannot create duplicate wallets (user_id is
     * unique).
     */
    public function getOrCreateWallet(User $user): Wallet
    {
        return Wallet::firstOrCreate(
            ['user_id' => $user->id],
            ['balance' => 0, 'locked_balance' => 0, 'currency' => 'NGN', 'status' => 'active']
        );
    }

    /**
     * Fund a wallet (deposit). Called after the provider confirms payment.
     *
     * @param  string|null  $reference  Provider reference to store on the
     *                                  transaction (enables idempotency checks);
     *                                  defaults to a generated DEP reference.
     */
    public function fund(Wallet $wallet, float $amount, string $description = 'Wallet funding', ?string $reference = null): WalletTransaction
    {
        $this->assertPositive($amount);

        return DB::transaction(function () use ($wallet, $amount, $description, $reference): WalletTransaction {
            $locked = $this->lockRow($wallet);

            return $this->credit(
                $locked,
                $amount,
                WalletTransactionType::Deposit,
                $reference ?? $this->generateReference('DEP'),
                $description,
                $wallet,
            );
        });
    }

    /**
     * Lock funds for escrow (payment for a request).
     * Moves from available → locked balance.
     */
    public function lock(Wallet $wallet, float $amount, string $reference): WalletTransaction
    {
        $this->assertPositive($amount);

        return DB::transaction(function () use ($wallet, $amount, $reference): WalletTransaction {
            $locked = $this->lockRow($wallet);

            if ($locked->available_balance + 0.001 < $amount) {
                throw new \InvalidArgumentException('Insufficient available balance.');
            }

            $locked->update(['locked_balance' => $this->money($locked->locked_balance + $amount)]);
            $this->sync($wallet, $locked);

            return WalletTransaction::create([
                'wallet_id' => $locked->id,
                'user_id' => $locked->user_id,
                'type' => WalletTransactionType::Lock,
                'amount' => $amount,
                'balance_before' => $locked->balance,
                'balance_after' => $locked->balance, // total unchanged
                'reference' => $reference,
                'description' => 'Funds locked for escrow',
                'status' => 'completed',
            ]);
        });
    }

    /**
     * Return locked escrow funds to the available balance (refund of a
     * wallet-paid errand).
     *
     * Only for WALLET payments — card payments never locked anything, so
     * calling this for them would release some other errand's escrow. Go
     * through EscrowService, which picks the right operation per payment.
     *
     * @throws \RuntimeException when less is locked than requested (ledger
     *                           inconsistency — fail loudly, never clamp)
     */
    public function unlock(Wallet $wallet, float $amount, string $reference): WalletTransaction
    {
        $this->assertPositive($amount);

        return DB::transaction(function () use ($wallet, $amount, $reference): WalletTransaction {
            $locked = $this->lockRow($wallet);
            $this->assertLockedCovers($locked, $amount, $reference);

            $locked->update(['locked_balance' => $this->money(max(0, $locked->locked_balance - $amount))]);
            $this->sync($wallet, $locked);

            return WalletTransaction::create([
                'wallet_id' => $locked->id,
                'user_id' => $locked->user_id,
                'type' => WalletTransactionType::Unlock,
                'amount' => $amount,
                'balance_before' => $locked->balance,
                'balance_after' => $locked->balance,
                'reference' => $reference,
                'description' => 'Escrow funds returned to available balance',
                'status' => 'completed',
            ]);
        });
    }

    /**
     * Settle locked escrow OUT of a wallet (release-to-errander flows).
     *
     * Unlike unlock(), which returns escrow to the available balance, this
     * permanently removes the funds from the requester's wallet so they can
     * be paid to the errander.
     *
     * Only for WALLET payments — see unlock().
     *
     * @throws \RuntimeException when less is locked than requested
     */
    public function consumeEscrow(Wallet $wallet, float $amount, string $reference): WalletTransaction
    {
        $this->assertPositive($amount);

        return DB::transaction(function () use ($wallet, $amount, $reference): WalletTransaction {
            $locked = $this->lockRow($wallet);
            $this->assertLockedCovers($locked, $amount, $reference);

            $balanceBefore = $locked->balance;
            $balanceAfter = $this->money($balanceBefore - $amount);

            $locked->update([
                'balance' => $balanceAfter,
                'locked_balance' => $this->money(max(0, $locked->locked_balance - $amount)),
            ]);
            $this->sync($wallet, $locked);

            return WalletTransaction::create([
                'wallet_id' => $locked->id,
                'user_id' => $locked->user_id,
                'type' => WalletTransactionType::Payment,
                'amount' => -$amount,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceAfter,
                'reference' => $reference,
                'description' => 'Escrow settled to errander',
                'status' => 'completed',
            ]);
        });
    }

    /**
     * Credit a refund to the available balance of a wallet.
     *
     * Used for CARD-paid errands: the money is held by the platform, not in
     * the requester's wallet, so a refund is a fresh credit.
     */
    public function creditRefund(Wallet $wallet, float $amount, string $reference, string $description = 'Refund for cancelled or disputed errand'): WalletTransaction
    {
        $this->assertPositive($amount);

        return DB::transaction(function () use ($wallet, $amount, $reference, $description): WalletTransaction {
            $locked = $this->lockRow($wallet);

            return $this->credit($locked, $amount, WalletTransactionType::Refund, $reference, $description, $wallet);
        });
    }

    /**
     * Credit payout to an errander's wallet.
     */
    public function creditPayout(Wallet $wallet, float $amount, string $reference, array $metadata = []): WalletTransaction
    {
        $this->assertPositive($amount);

        return DB::transaction(function () use ($wallet, $amount, $reference, $metadata): WalletTransaction {
            $locked = $this->lockRow($wallet);

            $txn = $this->credit(
                $locked,
                $amount,
                WalletTransactionType::Payout,
                $reference,
                'Earnings from completed request',
                $wallet,
                $metadata,
            );

            // Notify the errander AFTER the transaction commits. A failure in
            // FCM or mail must never roll back the wallet credit.
            DB::afterCommit(function () use ($txn, $amount): void {
                try {
                    $user = $txn->wallet?->user;
                    if ($user) {
                        \App\Models\AuditLog::log('payment.released', $user, $txn);

                        app(FcmService::class)->notifyUser(
                            userId: $user->id,
                            title: 'Payment Released 💸',
                            body: "₦{$amount} has been credited to your wallet.",
                            data: ['type' => 'payment_released', 'amount' => $amount],
                        );

                        \Illuminate\Support\Facades\Mail::to($user)->queue(
                            new \App\Mail\PaymentReleasedMail(
                                user: $user,
                                amount: number_format($amount),
                            )
                        );
                    }
                } catch (\Throwable $e) {
                    Log::error('Payout notification failed', [
                        'transaction_id' => $txn->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            });

            return $txn;
        });
    }

    /**
     * Transfer a tip from a requester's wallet to an errander's wallet.
     *
     * Debits the requester's available balance and credits the errander
     * atomically, recording both sides of the ledger.
     */
    public function transferTip(string $fromUserId, string $toUserId, float $amount, string $reference): void
    {
        if ($amount <= 0) {
            return;
        }

        DB::transaction(function () use ($fromUserId, $toUserId, $amount, $reference): void {
            $fromWallet = $this->getOrCreateWallet(User::findOrFail($fromUserId));
            $toWallet = $this->getOrCreateWallet(User::findOrFail($toUserId));

            // Lock both rows in a stable (id) order so two opposite transfers
            // can't deadlock each other.
            $rows = Wallet::whereKey([$fromWallet->id, $toWallet->id])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $from = $rows[$fromWallet->id];
            $to = $rows[$toWallet->id];

            if ($from->available_balance + 0.001 < $amount) {
                throw new \InvalidArgumentException('Insufficient wallet balance to send this tip.');
            }

            // Debit requester
            $fromBefore = $from->balance;
            $from->update(['balance' => $this->money($fromBefore - $amount)]);
            WalletTransaction::create([
                'wallet_id' => $from->id,
                'user_id' => $fromUserId,
                'type' => WalletTransactionType::Payment,
                'amount' => -$amount,
                'balance_before' => $fromBefore,
                'balance_after' => $from->balance,
                'reference' => $reference . '-OUT',
                'description' => 'Tip sent to errander',
                'status' => 'completed',
            ]);

            // Credit errander
            $this->credit($to, $amount, WalletTransactionType::Payout, $reference . '-IN', 'Tip received from requester');
        });
    }

    /**
     * Debit a wallet for a withdrawal to a bank account.
     *
     * The balance check runs against the row-locked wallet, so concurrent
     * withdrawals can't overdraw it. The caller initiates the bank transfer
     * afterwards and must call reverseWithdrawal() if the provider rejects it.
     */
    public function withdraw(Wallet $wallet, float $amount, array $bankDetails, ?string $idempotencyKey = null): array
    {
        // Fee and minimum come from the admin settings (FeeService); the old
        // config('errandboy.*') keys never existed, so admin changes were ignored.
        $fees = app(FeeService::class);
        $min = $fees->withdrawalRules()['min'];
        $quote = $fees->withdrawalQuote($amount);
        $fee = $quote['fee'];
        $netAmount = $this->money($quote['net_amount']);

        if ($amount < $min) {
            throw new \InvalidArgumentException('Minimum withdrawal amount is ₦'.number_format($min).'.');
        }

        return DB::transaction(function () use ($wallet, $amount, $fee, $netAmount, $bankDetails, $idempotencyKey): array {
            $locked = $this->lockRow($wallet);

            // Under the wallet lock, so two requests with the same key can't both pass
            if ($idempotencyKey !== null) {
                $existing = Withdrawal::where('user_id', $locked->user_id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing) {
                    return ['transaction' => $existing->walletTransaction, 'withdrawal' => $existing, 'replayed' => true];
                }
            }

            if ($locked->available_balance + 0.001 < $amount) {
                throw new \InvalidArgumentException('Insufficient available balance.');
            }

            $balanceBefore = $locked->balance;
            $balanceAfter = $this->money($balanceBefore - $amount);

            $locked->update(['balance' => $balanceAfter]);
            $this->sync($wallet, $locked);

            $txn = WalletTransaction::create([
                'wallet_id' => $locked->id,
                'user_id' => $locked->user_id,
                'type' => WalletTransactionType::Withdrawal,
                'amount' => $amount,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceAfter,
                'reference' => $this->generateReference('WTH'),
                'description' => "Withdrawal to {$bankDetails['account_number']}",
                'status' => 'completed',
            ]);

            $withdrawal = Withdrawal::create([
                'user_id' => $locked->user_id,
                'wallet_transaction_id' => $txn->id,
                'amount' => $amount,
                'fee' => $fee,
                'net_amount' => $netAmount,
                'bank_code' => $bankDetails['bank_code'],
                'account_number' => $bankDetails['account_number'],
                'account_name' => $bankDetails['account_name'],
                'narration' => $bankDetails['narration'] ?? 'Olujise earnings withdrawal',
                'status' => 'pending',
                'idempotency_key' => $idempotencyKey,
            ]);

            return ['transaction' => $txn, 'withdrawal' => $withdrawal, 'replayed' => false];
        });
    }

    /**
     * Put a withdrawal's money back in the wallet. Idempotent: the refund
     * happens exactly once, when the withdrawal moves out of a refundable
     * state.
     *
     *  - pending → failed:     the provider rejected the transfer
     *  - completed → reversed: the bank returned money already paid out
     *
     * @return bool True if this call performed the reversal.
     */
    public function reverseWithdrawal(Withdrawal $withdrawal, string $reason): bool
    {
        return DB::transaction(function () use ($withdrawal, $reason): bool {
            /** @var Withdrawal|null $row */
            $row = Withdrawal::whereKey($withdrawal->id)->lockForUpdate()->first();

            if (! $row || ! in_array($row->status, ['pending', 'completed'], true)) {
                return false; // already failed/reversed — refunded before
            }

            $wasCompleted = $row->status === 'completed';
            $row->update([
                'status' => $wasCompleted ? 'reversed' : 'failed',
                'failure_reason' => Str::limit($reason, 480),
                $wasCompleted ? 'reversed_at' : 'failed_at' => now(),
            ]);
            $withdrawal->setRawAttributes($row->getAttributes(), true);

            $wallet = Wallet::where('user_id', $row->user_id)->lockForUpdate()->firstOrFail();

            $this->credit(
                $wallet,
                (float) $row->amount,
                WalletTransactionType::Refund,
                'WTH-REV-' . $row->id,
                'Withdrawal reversed: ' . Str::limit($reason, 180),
            );

            if ($row->wallet_transaction_id) {
                WalletTransaction::whereKey($row->wallet_transaction_id)->update(['status' => 'reversed']);
            }

            return true;
        });
    }

    // ── Internals ────────────────────────────────────────────

    /**
     * Re-read the wallet with a row lock. Must be called inside a transaction.
     */
    private function lockRow(Wallet $wallet): Wallet
    {
        return Wallet::whereKey($wallet->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Add to a row-locked wallet's balance and write the ledger entry.
     */
    private function credit(
        Wallet $locked,
        float $amount,
        WalletTransactionType $type,
        string $reference,
        string $description,
        ?Wallet $callerCopy = null,
        array $metadata = [],
    ): WalletTransaction {
        $balanceBefore = $locked->balance;
        $balanceAfter = $this->money($balanceBefore + $amount);

        $locked->update(['balance' => $balanceAfter]);

        if ($callerCopy) {
            $this->sync($callerCopy, $locked);
        }

        return WalletTransaction::create([
            'wallet_id' => $locked->id,
            'user_id' => $locked->user_id,
            'type' => $type,
            'amount' => $amount,
            'balance_before' => $balanceBefore,
            'balance_after' => $balanceAfter,
            'reference' => $reference,
            'description' => $description,
            'metadata' => $metadata,
            'status' => 'completed',
        ]);
    }

    /**
     * Keep the caller's Wallet instance in step with the locked row, so code
     * that reads $wallet->balance after a call sees the new value.
     */
    private function sync(Wallet $callerCopy, Wallet $locked): void
    {
        if ($callerCopy !== $locked) {
            $callerCopy->setRawAttributes($locked->getAttributes(), true);
        }
    }

    private function assertLockedCovers(Wallet $locked, float $amount, string $reference): void
    {
        if ($locked->locked_balance + 0.001 < $amount) {
            Log::critical('Wallet escrow inconsistency: locked balance below escrow amount', [
                'wallet_id' => $locked->id,
                'locked_balance' => $locked->locked_balance,
                'requested' => $amount,
                'reference' => $reference,
            ]);

            throw new \RuntimeException(
                "Wallet {$locked->id} has ₦{$locked->locked_balance} locked but ₦{$amount} was requested ({$reference})."
            );
        }
    }

    private function assertPositive(float $amount): void
    {
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Amount must be greater than zero.');
        }
    }

    /** Round to kobo so float arithmetic can't drift the stored balance. */
    private function money(float $value): float
    {
        return round($value, 2);
    }

    private function generateReference(string $prefix): string
    {
        return strtoupper("{$prefix}-" . now()->format('Ymd') . '-' . Str::random(6));
    }
}
