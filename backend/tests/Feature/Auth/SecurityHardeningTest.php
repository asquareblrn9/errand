<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Enums\BidStatus;
use App\Enums\RequestStatus;
use App\Enums\UserRole;
use App\Enums\VerificationCodeType;
use App\Models\Bid;
use App\Models\Category;
use App\Models\Company;
use App\Models\Delivery;
use App\Models\Dispute;
use App\Models\User;
use App\Models\VerificationCode;
use App\Services\AuthService;
use Database\Seeders\CategorySeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        $this->seed(CategorySeeder::class);
    }

    // ── OTPs ─────────────────────────────────────────────────

    #[Test]
    public function otp_codes_are_stored_hashed(): void
    {
        $user = $this->user();
        $code = app(AuthService::class)->sendVerificationCode($user, VerificationCodeType::PasswordReset);

        $stored = VerificationCode::where('user_id', $user->id)->value('code');
        $this->assertNotSame($code, $stored);
        $this->assertSame(64, strlen($stored));
    }

    #[Test]
    public function a_code_is_burned_after_five_wrong_guesses(): void
    {
        $user = $this->user();
        $service = app(AuthService::class);
        $code = $service->sendVerificationCode($user, VerificationCodeType::PasswordReset);
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse($service->verifyCode($user, VerificationCodeType::PasswordReset, $wrong));
        }

        // Even the right code no longer works
        $this->assertFalse($service->verifyCode($user, VerificationCodeType::PasswordReset, $code));
    }

    #[Test]
    public function reset_password_does_not_reveal_unknown_emails(): void
    {
        $this->postJson('/api/v1/auth/reset-password', [
            'email' => 'nobody@example.com', 'code' => '123456',
            'password' => 'NewSecurePass9!xq', 'password_confirmation' => 'NewSecurePass9!xq',
        ])->assertStatus(422)->assertJsonValidationErrors(['code'])->assertJsonMissingValidationErrors(['email']);
    }

    // ── Sessions ─────────────────────────────────────────────

    #[Test]
    public function a_suspended_user_cannot_refresh_or_keep_using_tokens(): void
    {
        $user = $this->user();
        $login = app(AuthService::class)->login($user->email, 'password');
        $refresh = $login['refresh_token']['plain_text'];
        $access = $login['token']->plainTextToken;

        $admin = User::factory()->admin()->create();
        $admin->assignRole(UserRole::Admin);
        $this->withToken($admin->createToken('t')->plainTextToken)
            ->putJson("/api/v1/admin/users/{$user->id}/suspend")->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($access)->getJson('/api/v1/me')->assertUnauthorized();
        $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $refresh])->assertUnauthorized();
    }

    #[Test]
    public function access_tokens_expire(): void
    {
        $this->assertNotNull(config('sanctum.expiration'));

        $user = $this->user();
        $token = $user->createToken('t')->plainTextToken;

        $this->travel((int) config('sanctum.expiration') + 1)->minutes();
        $this->withToken($token)->getJson('/api/v1/me')->assertUnauthorized();
    }

    // ── Rate limits ──────────────────────────────────────────

    #[Test]
    public function login_is_limited_per_account(): void
    {
        $user = $this->user();

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/login', ['login' => $user->email, 'password' => 'wrong']);
        }

        $this->postJson('/api/v1/auth/login', ['login' => $user->email, 'password' => 'wrong'])->assertStatus(429);

        // A different account from the same IP is not locked out
        $other = $this->user();
        $this->postJson('/api/v1/auth/login', ['login' => $other->email, 'password' => 'wrong'])->assertStatus(422);
    }

    // ── Access checks ────────────────────────────────────────

    #[Test]
    public function only_admins_can_resolve_or_request_evidence_on_disputes(): void
    {
        [$requester, $errander, $dispute] = $this->disputeInAdminDecision();

        foreach ([$requester, $errander] as $party) {
            $this->app['auth']->forgetGuards();
            $token = $party->createToken('t')->plainTextToken;

            $this->withToken($token)->postJson("/api/v1/disputes/{$dispute->id}/resolve", [
                'outcome' => 'full_refund', 'note' => 'I win',
            ])->assertForbidden();

            $this->withToken($token)->postJson("/api/v1/disputes/{$dispute->id}/request-evidence", [
                'note' => 'fake admin note',
            ])->assertForbidden();
        }

        $this->assertSame('admin_decision', $dispute->fresh()->status);
    }

    #[Test]
    public function delivery_timeline_is_only_visible_to_the_parties(): void
    {
        [$requester, $errander, $dispute] = $this->disputeInAdminDecision();
        $stranger = $this->user();

        $this->withToken($stranger->createToken('t')->plainTextToken)
            ->getJson("/api/v1/deliveries/{$dispute->bid_id}/timeline")->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->withToken($requester->createToken('t')->plainTextToken)
            ->getJson("/api/v1/deliveries/{$dispute->bid_id}/timeline")->assertOk();
    }

    #[Test]
    public function company_members_are_only_visible_inside_the_company(): void
    {
        $owner = $this->user();
        $company = Company::create([
            'name' => 'Acme', 'slug' => 'acme-' . uniqid(), 'owner_id' => $owner->id, 'email' => 'a@acme.test',
        ]);

        $this->withToken($this->user()->createToken('t')->plainTextToken)
            ->getJson("/api/v1/companies/{$company->id}/members")->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->withToken($owner->createToken('t')->plainTextToken)
            ->getJson("/api/v1/companies/{$company->id}/members")->assertOk();
    }

    #[Test]
    public function chat_messages_broadcast_on_a_private_channel(): void
    {
        $event = new \App\Events\MessageSent(new \App\Models\Message(['conversation_id' => 'abc']));

        $this->assertInstanceOf(\Illuminate\Broadcasting\PrivateChannel::class, $event->broadcastOn());
        $this->assertSame('private-conversation.abc', $event->broadcastOn()->name);
    }

    // ── Helpers ──────────────────────────────────────────────

    private function user(): User
    {
        $u = User::factory()->requester()->create([
            'email_verified_at' => now(), 'phone_verified_at' => now(), 'kyc_tier' => 1,
        ]);
        $u->assignRole(UserRole::Requester);

        return $u;
    }

    private function disputeInAdminDecision(): array
    {
        $requester = $this->user();
        $errander = User::factory()->errander()->create();
        $errander->assignRole(UserRole::Errander);

        $request = \App\Models\Request::create([
            'user_id' => $requester->id, 'category_id' => Category::first()->id,
            'title' => 'T', 'description' => 'D', 'location' => 'L', 'status' => RequestStatus::Disputed,
        ]);
        $bid = Bid::create([
            'request_id' => $request->id, 'errander_id' => $errander->id,
            'goods_amount' => 4000, 'service_fee' => 1000, 'platform_fee' => 250, 'total_amount' => 5250,
            'status' => BidStatus::Completed,
        ]);
        $delivery = Delivery::create([
            'bid_id' => $bid->id, 'request_id' => $request->id, 'errander_id' => $errander->id,
            'dispute_window_hours' => 24, 'confirmed' => true, 'confirmed_at' => now(),
            'dispute_window_closes_at' => now()->addDay(),
        ]);
        $dispute = Dispute::create([
            'delivery_id' => $delivery->id, 'request_id' => $request->id, 'bid_id' => $bid->id,
            'raised_by' => $requester->id, 'errander_id' => $errander->id,
            'reason' => 'Wrong item', 'description' => 'Got the wrong one', 'status' => 'admin_decision',
        ]);

        return [$requester, $errander, $dispute];
    }
}
