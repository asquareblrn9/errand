<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class TwoFactorTest extends TestCase
{
    use RefreshDatabase;

    private Google2FA $g2fa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        $this->g2fa = new Google2FA;
    }

    /** @return array{0: User, 1: string} user with 2FA on, and its secret */
    private function userWith2FA(): array
    {
        $secret = $this->g2fa->generateSecretKey();
        $user = User::factory()->requester()->create([
            'email' => 'twofa@example.com',
            'password' => 'Password1!',
            'email_verified_at' => now(),
            'two_factor_secret' => encrypt($secret),
            'two_factor_enabled' => true,
        ]);

        return [$user, $secret];
    }

    public function test_disabling_2fa_requires_a_valid_code(): void
    {
        [$user, $secret] = $this->userWith2FA();
        $token = $user->createToken('t')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/auth/disable-2fa')
            ->assertStatus(422)->assertJsonValidationErrors('code');
        $this->withToken($token)->postJson('/api/v1/auth/disable-2fa', ['code' => '000000'])
            ->assertStatus(422);
        $this->assertTrue($user->fresh()->two_factor_enabled);

        $this->withToken($token)->postJson('/api/v1/auth/disable-2fa', ['code' => $this->g2fa->getCurrentOtp($secret)])
            ->assertOk();
        $this->assertFalse($user->fresh()->two_factor_enabled);
    }

    public function test_disable_locks_after_five_wrong_codes(): void
    {
        [$user, $secret] = $this->userWith2FA();
        $token = $user->createToken('t')->plainTextToken;

        for ($i = 0; $i < 5; $i++) {
            $this->withToken($token)->postJson('/api/v1/auth/disable-2fa', ['code' => '000000'])->assertStatus(422);
        }

        // Even the right code is refused while locked
        $this->withToken($token)->postJson('/api/v1/auth/disable-2fa', ['code' => $this->g2fa->getCurrentOtp($secret)])
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'Too many invalid codes. Try again in 15 minutes.');
        $this->assertTrue($user->fresh()->two_factor_enabled);
    }

    public function test_enable_is_refused_while_2fa_is_on(): void
    {
        [$user, $secret] = $this->userWith2FA();
        $before = $user->two_factor_secret;

        $this->withToken($user->createToken('t')->plainTextToken)->postJson('/api/v1/auth/enable-2fa')
            ->assertStatus(400);

        $this->assertTrue($user->fresh()->two_factor_enabled);
        $this->assertSame($before, $user->fresh()->two_factor_secret);
    }

    public function test_a_login_code_cannot_be_replayed(): void
    {
        [, $secret] = $this->userWith2FA();
        $code = $this->g2fa->getCurrentOtp($secret);

        $temp1 = $this->postJson('/api/v1/auth/login', ['login' => 'twofa@example.com', 'password' => 'Password1!'])
            ->assertOk()->json('data.temp_token');
        $this->postJson('/api/v1/auth/login-2fa', ['temp_token' => $temp1, 'code' => $code])->assertOk();

        $temp2 = $this->postJson('/api/v1/auth/login', ['login' => 'twofa@example.com', 'password' => 'Password1!'])
            ->json('data.temp_token');
        $this->postJson('/api/v1/auth/login-2fa', ['temp_token' => $temp2, 'code' => $code])->assertStatus(422);
    }
}
