<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\BidStatus;
use App\Enums\RequestStatus;
use App\Models\Bid;
use App\Models\EscrowTransaction;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * PaymentGatewayService
 *
 * Handles payment initiation for accepted bids via wallet or card providers.
 * Card providers are resolved dynamically via PaymentProviderResolver.
 */
class PaymentGatewayService
{
    public function __construct(
        private readonly WalletService $walletService,
        private readonly DeliveryService $deliveryService,
        private readonly PaymentProviderResolver $providerResolver,
    ) {}

    /**
     * Initiate payment for an accepted bid.
     *
     * @param  string  $method   'wallet' | 'card'
     * @param  string|null  $provider  Provider slug for card payments (e.g. 'paystack')
     * @return array{payment: Payment, payment_url: string|null, provider_ref: string}
     *
     * @throws \InvalidArgumentException
     */
    public function initiate(User $requester, Bid $bid, string $method = 'wallet', ?string $provider = null, ?string $platform = null, ?string $returnScheme = null): array
    {
        // Step 1 (locked): serialize on the bid row so two concurrent
        // initiations can't both pass the "already paid / in progress" checks.
        // Wallet payments complete entirely inside this transaction; card
        // payments only record the pending Payment here.
        $prepared = DB::transaction(function () use ($requester, $bid, $method, $provider): array {
            /** @var Bid $lockedBid */
            $lockedBid = Bid::whereKey($bid->id)->lockForUpdate()->firstOrFail();

            if ($lockedBid->status !== BidStatus::Accepted) {
                throw new \InvalidArgumentException('Payment can only be made for accepted bids.');
            }

            $paidAlready = Payment::where('bid_id', $lockedBid->id)->where('status', 'successful')->exists();
            if ($paidAlready) {
                throw new \InvalidArgumentException('This bid has already been paid for.');
            }

            // Cancelled/failed payments are terminal and don't block a retry.
            $pendingAlready = Payment::where('bid_id', $lockedBid->id)->where('status', 'pending')->exists();
            if ($pendingAlready) {
                throw new \InvalidArgumentException('A payment is already in progress for this bid. Please wait or verify the existing payment.');
            }

            $providerRef = $this->generateProviderRef();

            if ($method === 'wallet') {
                return ['result' => $this->processWalletPayment($requester, $lockedBid, $providerRef)];
            }

            return ['pending' => $this->createPendingGatewayPayment($requester, $lockedBid, $method, $provider, $providerRef)];
        });

        if (isset($prepared['result'])) {
            return $prepared['result'];
        }

        // Step 2 (unlocked): call the provider outside the transaction so a
        // slow provider never holds the bid lock.
        return $this->startGatewayCheckout($requester, $bid, $prepared['pending'], $platform, $returnScheme);
    }

    /**
     * Confirm a payment and transition bid to PAYMENT_MADE.
     * Public so provider webhook handlers can call it.
     */
    public function confirmPayment(Payment $payment, mixed $providerTransactionId = null): void
    {
        DB::transaction(function () use ($payment, $providerTransactionId): void {
            // Idempotency guard: only a pending payment can be confirmed.
            // A concurrent webhook + client verify would otherwise double-fire
            // the escrow creation and state transitions below.
            $updated = Payment::whereKey($payment->id)
                ->where('status', 'pending')
                ->update([
                    'status' => 'successful',
                    'paid_at' => now(),
                    'metadata' => array_merge($payment->metadata ?? [], [
                        'provider_transaction_id' => $providerTransactionId,
                    ]),
                ]);

            if ($updated === 0) {
                Log::info('Payment confirmation skipped — already processed', [
                    'payment_id' => $payment->id,
                    'current_status' => $payment->fresh()->status,
                ]);

                return;
            }

            // Reload the row so the in-memory instance reflects the update —
            // the state machine guard reads $payment->status and would reject
            // the stale 'pending' value, rolling the whole confirmation back.
            $payment->refresh();

            $bid = $payment->bid;
            $bid->update(['status' => BidStatus::PaymentMade]);

            // Record escrow
            EscrowTransaction::create([
                'bid_id' => $bid->id,
                'request_id' => $bid->request_id,
                'requester_id' => $payment->user_id,
                'errander_id' => $bid->errander_id,
                'amount' => $payment->amount,
                'breakdown' => $payment->breakdown,
                'status' => 'held',
                'held_at' => now(),
            ]);

            // Transition request: assigned → in_progress via state machine
            $request = $bid->request;
            if ($request && $request->status === RequestStatus::Assigned) {
                app(ErrandStateMachine::class)->transition(
                    $request,
                    RequestStatus::InProgress,
                    ['bid' => $bid, 'payment' => $payment],
                );
            }

            // Notify errander
            if ($bid->errander) {
                \App\Models\AuditLog::log(
                    action: 'payment.received',
                    actor: $bid->errander,
                    model: $payment,
                    metadata: [
                        'request_title' => $request?->title,
                        'amount' => $payment->amount,
                    ]
                );

                app(FcmService::class)->notifyUser(
                    userId: $bid->errander_id,
                    title: 'Payment Received 💰',
                    body: "Payment of ₦{$payment->amount} received for \"{$request?->title}\". You can now start the errand.",
                    data: ['type' => 'payment_received', 'bid_id' => $bid->id, 'request_id' => $bid->request_id],
                );

                // Queue email notification
                \Illuminate\Support\Facades\Mail::to($bid->errander)->queue(
                    new \App\Mail\PaymentReceivedMail(
                        user: $bid->errander,
                        requestTitle: $request?->title ?? 'your request',
                        amount: number_format($payment->amount),
                        requestId: $bid->request_id,
                    )
                );
            }

            Log::info('Payment confirmed', [
                'payment_id' => $payment->id,
                'bid_id' => $payment->bid_id,
                'request_id' => $payment->request_id,
            ]);
        });
    }

    /**
     * Handle a failed payment — unlock escrow if wallet, keep bid as accepted.
     */
    public function handleFailedPayment(Payment $payment, string $reason): void
    {
        DB::transaction(function () use ($payment, $reason): void {
            // Idempotency guard: don't overwrite a payment that was already
            // confirmed by a concurrent webhook.
            $updated = Payment::whereKey($payment->id)
                ->where('status', 'pending')
                ->update([
                    'status' => 'failed',
                    'failed_at' => now(),
                    'failure_reason' => $reason,
                ]);

            if ($updated === 0) {
                return;
            }

            // Refund wallet lock if applicable
            if ($payment->payment_method === 'wallet') {
                $wallet = $this->walletService->getOrCreateWallet($payment->user);
                $this->walletService->unlock($wallet, $payment->amount, $payment->provider_ref);
            }

            Log::info('Payment failed', [
                'payment_id' => $payment->id,
                'reason' => $reason,
            ]);
        });
    }

    /**
     * Handle a cancelled card payment — terminal, bid stays accepted so the
     * requester can pay again.
     */
    public function handleCancelledPayment(Payment $payment, string $reason = 'Payment cancelled by customer.'): void
    {
        DB::transaction(function () use ($payment, $reason): void {
            $updated = Payment::whereKey($payment->id)
                ->where('status', 'pending')
                ->update([
                    'status' => 'cancelled',
                    'failed_at' => now(),
                    'failure_reason' => $reason,
                ]);

            if ($updated > 0) {
                Log::info('Payment cancelled', [
                    'payment_id' => $payment->id,
                    'reason' => $reason,
                ]);
            }
        });
    }

    /**
     * Retry verification of a pending card payment.
     */
    public function retryCardVerification(Payment $payment): array
    {
        $payment->increment('retry_count');

        $provider = $this->providerResolver->resolve($payment->provider);

        return $provider->verifyPayment($payment->provider_ref);
    }

    // ── Webhook dispatchers ───────────────────────────────────

    /**
     * Handle Flutterwave webhook (delegates to provider).
     */
    public function handleFlutterwaveWebhook(array $payload): void
    {
        $this->providerResolver->resolve('flutterwave')->handleWebhook($payload);
    }

    /**
     * Handle Paystack webhook (delegates to provider).
     */
    public function handlePaystackWebhook(array $payload): void
    {
        $this->providerResolver->resolve('paystack')->handleWebhook($payload);
    }

    // ── Private helpers ───────────────────────────────────────

    /**
     * Process payment directly from wallet balance.
     */
    private function processWalletPayment(User $requester, Bid $bid, string $providerRef): array
    {
        return DB::transaction(function () use ($requester, $bid, $providerRef): array {
            $wallet = $this->walletService->getOrCreateWallet($requester);
            $amount = $bid->total_amount;

            // Check sufficient available balance
            if ($wallet->available_balance < $amount) {
                throw new \InvalidArgumentException(
                    "Insufficient wallet balance. Available: ₦{$wallet->available_balance}, Required: ₦{$amount}"
                );
            }

            // Lock funds in escrow (moves from available → locked)
            $this->walletService->lock($wallet, $amount, $providerRef);

            // Create payment record (wallet = instantly confirmed)
            $payment = Payment::create([
                'bid_id' => $bid->id,
                'request_id' => $bid->request_id,
                'user_id' => $requester->id,
                'provider' => 'wallet',
                'provider_ref' => $providerRef,
                'amount' => $amount,
                // Snapshots the errander commission rate at payment time
                'breakdown' => app(FeeService::class)->paymentBreakdown($bid),
                'currency' => 'NGN',
                'status' => 'successful',
                'payment_method' => 'wallet',
                'paid_at' => now(),
            ]);

            // Transition bid + record escrow + notify errander
            $bid->update(['status' => BidStatus::PaymentMade]);

            EscrowTransaction::create([
                'bid_id' => $bid->id,
                'request_id' => $bid->request_id,
                'requester_id' => $requester->id,
                'errander_id' => $bid->errander_id,
                'amount' => $amount,
                'breakdown' => $payment->breakdown,
                'status' => 'held',
                'held_at' => now(),
            ]);

            // Transition request via state machine
            $request = $bid->request;
            if ($request && $request->status === RequestStatus::Assigned) {
                app(ErrandStateMachine::class)->transition(
                    $request,
                    RequestStatus::InProgress,
                    ['bid' => $bid, 'payment' => $payment],
                );
            }

            // Notify errander
            if ($bid->errander) {
                \App\Models\AuditLog::log(
                    action: 'payment.received',
                    actor: $bid->errander,
                    model: $payment,
                    metadata: ['request_title' => $request?->title, 'amount' => $amount]
                );

                app(FcmService::class)->notifyUser(
                    userId: $bid->errander_id,
                    title: 'Payment Received 💰',
                    body: "Payment of ₦{$amount} received for \"{$request?->title}\". You can now start the errand.",
                    data: ['type' => 'payment_received', 'bid_id' => $bid->id, 'request_id' => $bid->request_id],
                );

                // Queue email notification
                \Illuminate\Support\Facades\Mail::to($bid->errander)->queue(
                    new \App\Mail\PaymentReceivedMail(
                        user: $bid->errander,
                        requestTitle: $request?->title ?? 'your request',
                        amount: number_format($amount),
                        requestId: $bid->request_id,
                    )
                );
            }

            return [
                'payment' => $payment,
                'payment_url' => null,
                'provider_ref' => $providerRef,
                'wallet_balance' => $wallet->fresh()->available_balance,
            ];
        });
    }

    /**
     * Process payment through external gateway (config-driven provider).
     */
    private function createPendingGatewayPayment(User $requester, Bid $bid, string $method, ?string $providerSlug, string $providerRef): array
    {
        $providerSlug = $providerSlug ?: config('payment.default_card_provider', 'flutterwave');

        $provider = $this->providerResolver->resolve($providerSlug);

        $payment = Payment::create([
            'bid_id' => $bid->id,
            'request_id' => $bid->request_id,
            'user_id' => $requester->id,
            'provider' => $provider->name(),
            'provider_ref' => $providerRef,
            'amount' => $bid->total_amount,
            // Snapshots the errander commission rate at payment time
            'breakdown' => app(FeeService::class)->paymentBreakdown($bid),
            'currency' => 'NGN',
            'status' => 'pending',
            'payment_method' => $method,
        ]);

        return ['payment' => $payment, 'provider' => $provider];
    }

    /**
     * Open the provider checkout for a pending payment. If the provider
     * call fails, the payment is marked failed so it doesn't block retries.
     */
    private function startGatewayCheckout(User $requester, Bid $bid, array $pending, ?string $platform, ?string $returnScheme): array
    {
        /** @var Payment $payment */
        $payment = $pending['payment'];
        $provider = $pending['provider'];

        // Platform-aware redirect URL
        $redirectUrl = $this->buildRedirectUrl($bid->request_id, $payment->provider_ref, $platform, $returnScheme);

        try {
            $result = $provider->initializePayment($requester, $payment, $redirectUrl);
        } catch (\Throwable $e) {
            $this->handleFailedPayment($payment, 'Could not start checkout: ' . $e->getMessage());

            throw $e;
        }

        return [
            'payment' => $payment,
            'payment_url' => $result['authorization_url'],
            'provider_ref' => $payment->provider_ref,
        ];
    }

    /**
     * Build a platform-aware redirect URL for payment providers.
     *
     * Web: return straight to the request page where the payment was
     * initiated — the frontend reads ?payment_ref= and verifies.
     * Mobile: return to the backend completion page, which auto-deep-links
     * into the app (olujise://) after the user finishes at the provider.
     */
    private function buildRedirectUrl(string $requestId, string $providerRef, ?string $platform = null, ?string $returnScheme = null): string
    {
        if ($platform === 'web') {
            return config('app.frontend_url') . "/requests/{$requestId}?payment_ref={$providerRef}";
        }

        return config('app.url') . "/api/v1/payments/complete/{$providerRef}";
    }

    private function generateProviderRef(): string
    {
        return 'EB-' . Str::upper(Str::random(10));
    }
}
