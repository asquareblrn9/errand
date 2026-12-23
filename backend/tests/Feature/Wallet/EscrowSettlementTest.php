<?php

declare(strict_types=1);

namespace Tests\Feature\Wallet;

use App\Enums\BidStatus;
use App\Enums\RequestStatus;
use App\Enums\UserRole;
use App\Models\Bid;
use App\Models\Category;
use App\Models\Delivery;
use App\Models\EscrowTransaction;
use App\Models\Payment;
use App\Models\User;
use App\Models\Wallet;
use App\Models\Withdrawal;
use App\Services\EscrowService;
use App\Services\WalletService;
use Database\Seeders\CategorySeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Money movement out of escrow: wallet vs card payments, isolation between
 * errands, idempotency, withdrawal reversal and the DB backstops.
 */
class EscrowSettlementTest extends TestCase
{
    use RefreshDatabase;

    private WalletService $wallets;

    private EscrowService $escrow;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        $this->seed(CategorySeeder::class);

        $this->wallets = app(WalletService::class);
        $this->escrow = app(EscrowService::class);
    }

    #[Test]
    public function card_payment_full_refund_credits_the_requester_wallet(): void
    {
        [$requester, $errander] = [$this->requester(), $this->errander()];
        $bid = $this->paidJob($requester, $errander, 'card', 10000);

        $this->assertTrue($this->escrow->refundInFull($bid->id, 'cancelled', 'T1'));

        $wallet = $this->walletOf($requester);
        $this->assertEquals(10000, $wallet->balance);
        $this->assertEquals(0, $wallet->locked_balance);
        $this->assertEquals(0, $this->walletOf($errander)->balance);
        $this->assertDatabaseHas('payments', ['bid_id' => $bid->id, 'status' => 'refunded']);
        $this->assertDatabaseHas('escrow_transactions', ['bid_id' => $bid->id, 'status' => 'refunded']);
    }

    #[Test]
    public function card_payment_settlement_never_touches_another_errands_wallet_escrow(): void
    {
        [$requester, $errander] = [$this->requester(), $this->errander()];
        $this->fundedWallet($requester, 20000);

        // Errand A: paid from the wallet — ₦20k locked
        $walletBid = $this->paidJob($requester, $errander, 'wallet', 20000);
        // Errand B: paid by card
        $cardBid = $this->paidJob($requester, $errander, 'card', 8000);

        // Refund B, then release B: neither may unlock or consume A's ₦20k
        $this->escrow->settle($cardBid->id, 3000, 4500, 'partial_refund', 'T2');

        $wallet = $this->walletOf($requester);
        $this->assertEquals(23000, $wallet->balance);       // 20k + 3k card refund
        $this->assertEquals(20000, $wallet->locked_balance); // A still fully locked
        $this->assertEquals(4500, $this->walletOf($errander)->balance);

        $this->assertDatabaseHas('escrow_transactions', ['bid_id' => $walletBid->id, 'status' => 'held']);
    }

    #[Test]
    public function wallet_payment_release_consumes_its_own_lock_and_pays_errander(): void
    {
        [$requester, $errander] = [$this->requester(), $this->errander()];
        $this->fundedWallet($requester, 15000);
        $bid = $this->paidJob($requester, $errander, 'wallet', 10000);

        $this->escrow->settle($bid->id, 0, 9000, 'auto', 'T3');

        $wallet = $this->walletOf($requester);
        $this->assertEquals(5000, $wallet->balance);
        $this->assertEquals(0, $wallet->locked_balance);
        $this->assertEquals(9000, $this->walletOf($errander)->balance); // ₦1k platform fee kept
        $this->assertDatabaseHas('escrow_transactions', ['bid_id' => $bid->id, 'status' => 'released']);
    }

    #[Test]
    public function wallet_payment_partial_refund_unlocks_refund_and_consumes_the_rest(): void
    {
        [$requester, $errander] = [$this->requester(), $this->errander()];
        $this->fundedWallet($requester, 10000);
        $bid = $this->paidJob($requester, $errander, 'wallet', 10000);

        $this->escrow->settle($bid->id, 6000, 4000, 'partial_refund', 'T4', 'refunded');

        $wallet = $this->walletOf($requester);
        $this->assertEquals(6000, $wallet->balance);
        $this->assertEquals(0, $wallet->locked_balance);
        $this->assertEquals(6000, $wallet->available_balance);
        $this->assertEquals(4000, $this->walletOf($errander)->balance);
    }

    #[Test]
    public function settling_twice_moves_money_only_once(): void
    {
        [$requester, $errander] = [$this->requester(), $this->errander()];
        $bid = $this->paidJob($requester, $errander, 'card', 10000);

        $this->assertTrue($this->escrow->settle($bid->id, 0, 9000, 'auto', 'T5'));
        $this->assertFalse($this->escrow->settle($bid->id, 0, 9000, 'auto', 'T5-again'));
        $this->assertFalse($this->escrow->refundInFull($bid->id, 'admin_cancel', 'T5-admin'));

        $this->assertEquals(9000, $this->walletOf($errander)->balance);
        $this->assertEquals(0, $this->walletOf($requester)->balance);
    }

    #[Test]
    public function payout_larger_than_the_payment_is_rejected(): void
    {
        [$requester, $errander] = [$this->requester(), $this->errander()];
        $bid = $this->paidJob($requester, $errander, 'card', 10000);

        $this->expectException(\InvalidArgumentException::class);
        $this->escrow->settle($bid->id, 2000, 9000, 'partial_refund', 'T6');
    }

    #[Test]
    public function scheduled_release_pays_once_and_completes_the_request(): void
    {
        [$requester, $errander] = [$this->requester(), $this->errander()];
        // goods 8,000 + service 2,000 (requester fee left at 0 for clarity)
        $bid = $this->paidJob($requester, $errander, 'card', 10000, RequestStatus::EscrowHold, goods: 8000);
        Delivery::create([
            'bid_id' => $bid->id, 'request_id' => $bid->request_id,
            'errander_id' => $errander->id, 'dispute_window_hours' => 24,
            'confirmed' => true, 'confirmed_at' => now()->subDays(2),
            'dispute_window_closes_at' => now()->subDay(),
        ]);

        $this->artisan('errand:release-expired-escrow')->assertSuccessful();
        $this->artisan('errand:release-expired-escrow')->assertSuccessful();

        // Goods in full + service minus 10% commission: 8,000 + 1,800
        $this->assertEquals(9800, $this->walletOf($errander)->balance);
        $this->assertDatabaseHas('requests', ['id' => $bid->request_id, 'status' => RequestStatus::Completed->value]);
        $this->assertDatabaseHas('escrow_transactions', ['bid_id' => $bid->id, 'status' => 'released', 'release_trigger' => 'auto']);
    }

    #[Test]
    public function rejected_bank_transfer_reverses_the_withdrawal(): void
    {
        Http::fake([
            config('services.paystack.base_url') . '/transferrecipient' => Http::response([
                'status' => false, 'message' => 'Account number is invalid.',
            ], 400),
        ]);

        $user = $this->requester();
        $this->fundedWallet($user, 50000);
        $this->bankAccount($user);

        $this->withToken($user->createToken('t')->plainTextToken)
            ->postJson('/api/v1/wallet/withdraw', ['amount' => 10000])
            ->assertStatus(422)
            ->assertJsonPath('code', 'transfer_failed');

        $this->assertEquals(50000, $this->walletOf($user)->balance);
        $this->assertDatabaseHas('withdrawals', ['user_id' => $user->id, 'status' => 'failed']);
        $this->assertDatabaseHas('wallet_transactions', ['user_id' => $user->id, 'type' => 'refund', 'amount' => 10000]);
    }

    #[Test]
    public function successful_withdrawal_records_the_transfer_reference(): void
    {
        Http::fake([
            config('services.paystack.base_url') . '/transferrecipient' => Http::response([
                'status' => true, 'data' => ['recipient_code' => 'RCP_x'],
            ], 200),
            config('services.paystack.base_url') . '/transfer' => Http::response([
                'status' => true, 'data' => ['transfer_code' => 'TRF_x', 'reference' => 'x', 'status' => 'pending'],
            ], 200),
        ]);

        $user = $this->requester();
        $this->fundedWallet($user, 50000);
        $this->bankAccount($user);

        $ref = $this->withToken($user->createToken('t')->plainTextToken)
            ->postJson('/api/v1/wallet/withdraw', ['amount' => 10000])
            ->assertCreated()
            ->json('data.reference');

        $this->assertDatabaseHas('withdrawals', ['user_id' => $user->id, 'provider' => 'paystack', 'provider_ref' => $ref]);
    }

    #[Test]
    public function reversing_a_withdrawal_twice_refunds_once(): void
    {
        $user = $this->requester();
        $wallet = $this->fundedWallet($user, 20000);
        $withdrawal = $this->wallets->withdraw($wallet, 5000, [
            'bank_code' => '044', 'account_number' => '0123456789', 'account_name' => 'J D',
        ])['withdrawal'];

        $this->assertTrue($this->wallets->reverseWithdrawal($withdrawal, 'rejected'));
        $this->assertFalse($this->wallets->reverseWithdrawal(Withdrawal::find($withdrawal->id), 'rejected'));

        $this->assertEquals(20000, $this->walletOf($user)->balance);
    }

    #[Test]
    public function withdrawal_cannot_spend_locked_escrow(): void
    {
        [$requester, $errander] = [$this->requester(), $this->errander()];
        $wallet = $this->fundedWallet($requester, 12000);
        $this->paidJob($requester, $errander, 'wallet', 10000);

        $this->expectException(\InvalidArgumentException::class);
        $this->wallets->withdraw($wallet, 5000, [
            'bank_code' => '044', 'account_number' => '0123456789', 'account_name' => 'J D',
        ]);
    }

    #[Test]
    public function database_rejects_a_negative_wallet_balance(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('CHECK constraints are added on Postgres/MySQL only.');
        }

        $wallet = $this->fundedWallet($this->requester(), 100);

        $this->expectException(QueryException::class);
        Wallet::whereKey($wallet->id)->update(['balance' => -1]);
    }

    #[Test]
    public function database_rejects_a_second_successful_payment_for_a_bid(): void
    {
        [$requester, $errander] = [$this->requester(), $this->errander()];
        $bid = $this->paidJob($requester, $errander, 'card', 1000);

        $this->expectException(QueryException::class);
        $this->payment($bid, $requester, 'card', 1000);
    }

    #[Test]
    public function admin_full_refund_from_the_dispute_window_returns_the_money(): void
    {
        [$requester, $errander] = [$this->requester(), $this->errander()];
        $bid = $this->paidJob($requester, $errander, 'card', 10000, RequestStatus::DisputeWindow);
        $delivery = Delivery::create([
            'bid_id' => $bid->id, 'request_id' => $bid->request_id, 'errander_id' => $errander->id,
            'dispute_window_hours' => 24, 'confirmed' => true, 'confirmed_at' => now(),
            'dispute_window_closes_at' => now()->addDay(),
        ]);
        $dispute = \App\Models\Dispute::create([
            'delivery_id' => $delivery->id, 'bid_id' => $bid->id, 'request_id' => $bid->request_id,
            'raised_by' => $requester->id, 'errander_id' => $errander->id,
            'reason' => 'Wrong item', 'description' => 'Not what I ordered', 'status' => 'admin_decision',
        ]);

        $admin = User::factory()->admin()->create();
        $admin->assignRole(UserRole::Admin);

        $this->withToken($admin->createToken('t')->plainTextToken)
            ->postJson("/api/v1/disputes/{$dispute->id}/resolve", ['outcome' => 'full_refund', 'note' => 'Refund approved'])
            ->assertOk();

        $this->assertEquals(10000, $this->walletOf($requester)->balance);
        $this->assertDatabaseHas('requests', ['id' => $bid->request_id, 'status' => RequestStatus::Refunded->value]);
    }

    // ── Helpers ──────────────────────────────────────────────

    /**
     * An accepted, paid bid with its escrow held — as PaymentGatewayService
     * leaves it. Wallet payments also lock the funds in the requester's wallet.
     */
    private function paidJob(User $requester, User $errander, string $method, float $amount, RequestStatus $status = RequestStatus::InProgress, ?float $goods = null): Bid
    {
        $request = \App\Models\Request::create([
            'user_id' => $requester->id, 'category_id' => Category::first()->id,
            'title' => 'T', 'description' => 'D', 'location' => 'L',
            'status' => $status,
        ]);

        $bid = Bid::create([
            'request_id' => $request->id, 'errander_id' => $errander->id,
            'goods_amount' => $goods ?? $amount, 'service_fee' => $amount - ($goods ?? $amount),
            'platform_fee' => 0, 'total_amount' => $amount,
            'status' => BidStatus::PaymentMade,
        ]);

        $payment = $this->payment($bid, $requester, $method, $amount);

        if ($method === 'wallet') {
            $this->wallets->lock($this->walletOf($requester), $amount, $payment->provider_ref);
        }

        EscrowTransaction::create([
            'bid_id' => $bid->id, 'request_id' => $request->id,
            'requester_id' => $requester->id, 'errander_id' => $errander->id,
            'amount' => $amount, 'breakdown' => [], 'status' => 'held', 'held_at' => now(),
        ]);

        return $bid;
    }

    private function payment(Bid $bid, User $requester, string $method, float $amount): Payment
    {
        return Payment::create([
            'bid_id' => $bid->id, 'request_id' => $bid->request_id, 'user_id' => $requester->id,
            'provider' => $method === 'wallet' ? 'wallet' : 'paystack',
            'provider_ref' => 'EB-' . \Illuminate\Support\Str::upper(\Illuminate\Support\Str::random(10)),
            'amount' => $amount, 'breakdown' => [], 'currency' => 'NGN',
            'status' => 'successful', 'payment_method' => $method, 'paid_at' => now(),
        ]);
    }

    private function walletOf(User $user): Wallet
    {
        return $this->wallets->getOrCreateWallet($user)->fresh();
    }

    private function fundedWallet(User $user, float $balance): Wallet
    {
        return Wallet::create(['user_id' => $user->id, 'balance' => $balance, 'currency' => 'NGN', 'status' => 'active']);
    }

    private function bankAccount(User $user): void
    {
        \App\Models\BankAccount::create([
            'user_id' => $user->id,
            'kyc_verification_id' => (string) \Illuminate\Support\Str::uuid(),
            'bank_name' => 'Access Bank', 'bank_code' => '044',
            'account_number' => '0123456789', 'account_name' => 'John Doe',
            'is_verified' => true, 'is_primary' => true,
        ]);
    }

    private function requester(): User
    {
        $u = User::factory()->requester()->create(['email_verified_at' => now(), 'phone_verified_at' => now(), 'kyc_tier' => 1]);
        $u->assignRole(UserRole::Requester);

        return $u;
    }

    private function errander(): User
    {
        $u = User::factory()->errander()->create(['email_verified_at' => now(), 'phone_verified_at' => now(), 'kyc_tier' => 1]);
        $u->assignRole(UserRole::Errander);

        return $u;
    }
}
