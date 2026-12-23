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
use App\Models\PlatformSetting;
use App\Models\User;
use App\Services\FeeService;
use App\Services\WalletService;
use Database\Seeders\CategorySeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Two-sided fee model: requester pays 5% of (goods + service) on top; the
 * errander gets goods in full plus service minus 10% commission.
 *
 * Worked example used throughout: goods ₦50,000 + service ₦5,000.
 *   requester pays ₦57,750 · errander gets ₦54,500 · platform keeps ₦3,250
 */
class FeeModelTest extends TestCase
{
    use RefreshDatabase;

    private FeeService $fees;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        $this->seed(CategorySeeder::class);
        $this->fees = app(FeeService::class);
    }

    #[Test]
    public function bid_quote_adds_the_requester_fee_on_goods_and_service(): void
    {
        $quote = $this->fees->quoteBid(50000, 5000);

        $this->assertEquals(2750, $quote['platform_fee']);
        $this->assertEquals(57750, $quote['total_amount']);
    }

    #[Test]
    public function withdrawal_fee_and_minimum_follow_admin_settings(): void
    {
        $this->assertEquals(['amount' => 10000.0, 'fee' => 150.0, 'net_amount' => 9850.0], $this->fees->withdrawalQuote(10000));
        $this->assertEquals(200.0, $this->fees->withdrawalQuote(100000)['fee']); // capped

        PlatformSetting::set('withdrawal_fee_pct', 2);
        PlatformSetting::set('withdrawal_fee_cap', 500);
        PlatformSetting::set('min_withdrawal', 2000);

        $this->assertEquals(400.0, $this->fees->withdrawalQuote(20000)['fee']);
        $this->assertEquals(500.0, $this->fees->withdrawalQuote(100000)['fee']);
        $this->assertEquals(2000.0, $this->fees->withdrawalRules()['min']);
    }

    #[Test]
    public function admin_settings_drive_both_rates(): void
    {
        PlatformSetting::set('platform_commission_pct', 8);
        PlatformSetting::set('errander_commission_pct', 20);

        $this->assertEquals(4400, $this->fees->quoteBid(50000, 5000)['platform_fee']);
        $this->assertEquals(20.0, $this->fees->erranderCommissionPct());
    }

    #[Test]
    public function errander_gets_goods_in_full_and_service_minus_commission(): void
    {
        $payment = $this->paidErrand(50000, 5000);

        $s = $this->fees->erranderSettlement($payment);

        $this->assertEquals(500, $s['commission']);
        $this->assertEquals(54500, $s['payout']);
    }

    #[Test]
    public function commission_rate_is_fixed_when_the_requester_pays(): void
    {
        $payment = $this->paidErrand(50000, 5000); // snapshot at 10%
        PlatformSetting::set('errander_commission_pct', 50);

        $this->assertEquals(54500, $this->fees->erranderSettlement($payment->fresh())['payout']);
    }

    #[Test]
    public function partial_dispute_splits_payout_and_fees_by_the_same_share(): void
    {
        $payment = $this->paidErrand(50000, 5000);

        $split = $this->fees->partialSettlement($payment, 50);

        $this->assertEquals(28875, $split['refund']);   // half of 57,750 back
        $this->assertEquals(27250, $split['payout']);   // half of 54,500
        // platform keeps half of its 3,250
        $this->assertEquals(1625, 57750 - $split['refund'] - $split['payout']);
    }

    #[Test]
    public function escrow_release_pays_the_errander_and_records_platform_revenue(): void
    {
        $payment = $this->paidErrand(50000, 5000, RequestStatus::EscrowHold);
        Delivery::create([
            'bid_id' => $payment->bid_id, 'request_id' => $payment->request_id,
            'errander_id' => $payment->bid->errander_id, 'dispute_window_hours' => 24,
            'confirmed' => true, 'confirmed_at' => now()->subDays(2),
            'dispute_window_closes_at' => now()->subDay(),
        ]);

        $this->artisan('errand:release-expired-escrow')->assertSuccessful();

        $errander = User::find($payment->bid->errander_id);
        $this->assertEquals(54500, app(WalletService::class)->getOrCreateWallet($errander)->fresh()->balance);

        $settlement = EscrowTransaction::where('bid_id', $payment->bid_id)->first()->breakdown['settlement'];
        $this->assertEquals(3250, $settlement['platform_fee']);
        $this->assertEquals(500, $settlement['commission']);
    }

    #[Test]
    public function admin_dashboard_reports_fees_from_settlements(): void
    {
        $payment = $this->paidErrand(50000, 5000, RequestStatus::EscrowHold);
        Delivery::create([
            'bid_id' => $payment->bid_id, 'request_id' => $payment->request_id,
            'errander_id' => $payment->bid->errander_id, 'dispute_window_hours' => 24,
            'confirmed' => true, 'confirmed_at' => now()->subDays(2),
            'dispute_window_closes_at' => now()->subDay(),
        ]);
        $this->artisan('errand:release-expired-escrow');

        $admin = User::factory()->admin()->create();
        $admin->assignRole(UserRole::Admin);

        $stats = collect($this->withToken($admin->createToken('t')->plainTextToken)
            ->getJson('/api/v1/admin/dashboard')
            ->assertOk()
            ->json('data.stats'))->keyBy('key');

        $this->assertEquals(3250, $stats['platform_fees']['value']);
    }

    // ── Helpers ──────────────────────────────────────────────

    /** A card-paid errand with escrow held, priced through FeeService. */
    private function paidErrand(float $goods, float $service, RequestStatus $status = RequestStatus::InProgress): Payment
    {
        $requester = User::factory()->requester()->create();
        $requester->assignRole(UserRole::Requester);
        $errander = User::factory()->errander()->create();
        $errander->assignRole(UserRole::Errander);

        $request = \App\Models\Request::create([
            'user_id' => $requester->id, 'category_id' => Category::first()->id,
            'title' => 'T', 'description' => 'D', 'location' => 'L', 'status' => $status,
        ]);

        $bid = Bid::create(['request_id' => $request->id, 'errander_id' => $errander->id, 'status' => BidStatus::PaymentMade]
            + $this->fees->quoteBid($goods, $service));

        $payment = Payment::create([
            'bid_id' => $bid->id, 'request_id' => $request->id, 'user_id' => $requester->id,
            'provider' => 'paystack', 'provider_ref' => 'EB-' . strtoupper(\Illuminate\Support\Str::random(10)),
            'amount' => $bid->total_amount, 'breakdown' => $this->fees->paymentBreakdown($bid),
            'currency' => 'NGN', 'status' => 'successful', 'payment_method' => 'card', 'paid_at' => now(),
        ]);

        EscrowTransaction::create([
            'bid_id' => $bid->id, 'request_id' => $request->id,
            'requester_id' => $requester->id, 'errander_id' => $errander->id,
            'amount' => $bid->total_amount, 'breakdown' => $payment->breakdown,
            'status' => 'held', 'held_at' => now(),
        ]);

        return $payment;
    }
}
