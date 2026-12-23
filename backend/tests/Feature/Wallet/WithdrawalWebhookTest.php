<?php

declare(strict_types=1);

namespace Tests\Feature\Wallet;

use App\Enums\UserRole;
use App\Models\User;
use App\Models\Wallet;
use App\Models\Withdrawal;
use App\Services\WalletService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Transfer webhooks + reconciliation drive withdrawals to their final state.
 * The provider API is the source of truth — webhook bodies are only a hint.
 */
class WithdrawalWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const PAYSTACK = 'https://api.paystack.co';

    private const FLW = 'https://api.flutterwave.com/v3';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);

        config([
            'services.paystack.base_url' => self::PAYSTACK,
            'services.paystack.secret_key' => 'sk_test_webhook',
            'services.flutterwave.base_url' => self::FLW,
            'services.flutterwave.secret_hash' => 'flw-hash',
        ]);
    }

    #[Test]
    public function paystack_transfer_success_completes_the_withdrawal(): void
    {
        [$user, $w] = $this->pendingWithdrawal('paystack');
        $this->fakePaystackTransfer($w, 'success');

        $this->paystackWebhook('transfer.success', $w)->assertOk();

        $this->assertSame('completed', $w->fresh()->status);
        $this->assertNotNull($w->fresh()->completed_at);
        $this->assertEquals(40000, $this->balance($user)); // stays debited
    }

    #[Test]
    public function paystack_transfer_failed_refunds_the_wallet(): void
    {
        [$user, $w] = $this->pendingWithdrawal('paystack');
        $this->fakePaystackTransfer($w, 'failed');

        $this->paystackWebhook('transfer.failed', $w)->assertOk();

        $this->assertSame('failed', $w->fresh()->status);
        $this->assertEquals(50000, $this->balance($user));
    }

    #[Test]
    public function the_provider_api_wins_over_the_webhook_body(): void
    {
        [$user, $w] = $this->pendingWithdrawal('paystack');
        $this->fakePaystackTransfer($w, 'failed'); // API says failed…

        $this->paystackWebhook('transfer.success', $w)->assertOk(); // …body says success

        $this->assertSame('failed', $w->fresh()->status);
        $this->assertEquals(50000, $this->balance($user));
    }

    #[Test]
    public function a_reversal_after_completion_refunds_exactly_once(): void
    {
        [$user, $w] = $this->pendingWithdrawal('paystack');

        $verify = fn (string $status) => [
            'status' => true,
            'data' => ['reference' => $w->provider_ref, 'status' => $status, 'amount' => 985000],
        ];
        Http::fake([self::PAYSTACK . '/transfer/verify/' . $w->provider_ref => Http::sequence()
            ->push($verify('success'))
            ->push($verify('reversed'))]);

        $this->paystackWebhook('transfer.success', $w)->assertOk();
        $this->assertSame('completed', $w->fresh()->status);

        $this->paystackWebhook('transfer.reversed', $w)->assertOk();
        $this->paystackWebhook('transfer.reversed', $w)->assertOk(); // replay

        $this->assertSame('reversed', $w->fresh()->status);
        $this->assertEquals(50000, $this->balance($user));
    }

    #[Test]
    public function an_unsigned_paystack_webhook_is_rejected(): void
    {
        [, $w] = $this->pendingWithdrawal('paystack');

        $this->postJson('/api/v1/payments/webhook/paystack', [
            'event' => 'transfer.failed', 'data' => ['reference' => $w->provider_ref],
        ], ['x-paystack-signature' => 'forged'])->assertStatus(401);

        $this->assertSame('pending', $w->fresh()->status);
    }

    #[Test]
    public function flutterwave_failed_transfer_refunds_the_wallet(): void
    {
        [$user, $w] = $this->pendingWithdrawal('flutterwave', transferId: '987');
        Http::fake([self::FLW . '/transfers/987' => Http::response([
            'status' => 'success',
            'data' => ['id' => 987, 'reference' => $w->provider_ref, 'status' => 'FAILED', 'amount' => 9850, 'complete_message' => 'Account resolve failed'],
        ])]);

        $this->postJson('/api/v1/payments/webhook/flutterwave', [
            'event' => 'transfer.completed',
            'data' => ['id' => 987, 'reference' => $w->provider_ref, 'status' => 'FAILED'],
        ], ['verif-hash' => 'flw-hash'])->assertOk();

        $this->assertSame('failed', $w->fresh()->status);
        $this->assertSame('Account resolve failed', $w->fresh()->failure_reason);
        $this->assertEquals(50000, $this->balance($user));
    }

    #[Test]
    public function flutterwave_webhook_supplies_a_missing_transfer_id(): void
    {
        [, $w] = $this->pendingWithdrawal('flutterwave');
        Http::fake([self::FLW . '/transfers/555' => Http::response([
            'status' => 'success',
            'data' => ['id' => 555, 'reference' => $w->provider_ref, 'status' => 'SUCCESSFUL', 'amount' => 9850],
        ])]);

        $this->postJson('/api/v1/payments/webhook/flutterwave', [
            'event' => 'transfer.completed',
            'data' => ['id' => 555, 'reference' => $w->provider_ref, 'status' => 'SUCCESSFUL'],
        ], ['verif-hash' => 'flw-hash'])->assertOk();

        $this->assertSame('555', $w->fresh()->provider_transfer_id);
        $this->assertSame('completed', $w->fresh()->status);
    }

    #[Test]
    public function provider_outage_fails_the_webhook_so_it_is_retried(): void
    {
        [, $w] = $this->pendingWithdrawal('paystack');
        Http::fake([self::PAYSTACK . '/transfer/verify/*' => Http::response(['message' => 'down'], 503)]);

        $this->paystackWebhook('transfer.success', $w)->assertStatus(500);

        $this->assertSame('pending', $w->fresh()->status);
    }

    #[Test]
    public function reconcile_command_settles_withdrawals_with_no_webhook(): void
    {
        [$user, $w] = $this->pendingWithdrawal('paystack');
        $w->forceFill(['created_at' => now()->subMinutes(30)])->save();
        $this->fakePaystackTransfer($w, 'failed');

        $this->artisan('withdrawals:reconcile')->assertSuccessful();

        $this->assertSame('failed', $w->fresh()->status);
        $this->assertEquals(50000, $this->balance($user));
    }

    #[Test]
    public function reconcile_ignores_fresh_withdrawals(): void
    {
        [, $w] = $this->pendingWithdrawal('paystack');
        Http::fake();

        $this->artisan('withdrawals:reconcile')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame('pending', $w->fresh()->status);
    }

    // ── Helpers ──────────────────────────────────────────────

    /** ₦50k wallet with a ₦10k withdrawal (net ₦9,850) already debited and sent. */
    private function pendingWithdrawal(string $provider, ?string $transferId = null): array
    {
        $user = User::factory()->requester()->create();
        $user->assignRole(UserRole::Requester);
        $wallet = Wallet::create(['user_id' => $user->id, 'balance' => 50000, 'currency' => 'NGN', 'status' => 'active']);

        $w = app(WalletService::class)->withdraw($wallet, 10000, [
            'bank_code' => '044', 'account_number' => '0123456789', 'account_name' => 'J D',
        ])['withdrawal'];

        $w->update([
            'provider' => $provider,
            'provider_ref' => 'TRF-' . strtoupper(\Illuminate\Support\Str::random(12)),
            'provider_transfer_id' => $transferId,
        ]);

        return [$user, $w->fresh()];
    }

    private function fakePaystackTransfer(Withdrawal $w, string $status): void
    {
        Http::fake([self::PAYSTACK . '/transfer/verify/' . $w->provider_ref => Http::response([
            'status' => true,
            'data' => ['reference' => $w->provider_ref, 'status' => $status, 'amount' => 985000, 'transfer_code' => 'TRF_x'],
        ])]);
    }

    private function paystackWebhook(string $event, Withdrawal $w): \Illuminate\Testing\TestResponse
    {
        $body = json_encode(['event' => $event, 'data' => ['reference' => $w->provider_ref, 'transfer_code' => 'TRF_x']]);

        return $this->call('POST', '/api/v1/payments/webhook/paystack', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => hash_hmac('sha512', $body, 'sk_test_webhook'),
        ], $body);
    }

    private function balance(User $user): float
    {
        return (float) Wallet::where('user_id', $user->id)->value('balance');
    }
}
