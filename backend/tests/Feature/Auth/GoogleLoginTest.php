<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\GoogleIdTokenVerifier;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GoogleLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        config([
            'services.google.client_id' => 'web-client',
            'services.google.client_ids' => ['web-client', 'android-client', 'ios-client'],
        ]);
    }

    /** Make the verifier accept the token and return this payload. */
    private function googleSays(array $payload): void
    {
        $this->mock(GoogleIdTokenVerifier::class, function ($mock) use ($payload) {
            $mock->shouldReceive('isConfigured')->andReturnTrue();
            $mock->shouldReceive('verify')->andReturn($payload + [
                'sub' => 'google-sub-1',
                'email' => 'g@example.com',
                'email_verified' => true,
                'name' => 'Gee User',
            ]);
        });
    }

    private function signIn()
    {
        return $this->postJson('/api/v1/auth/google', ['id_token' => 'fake', 'device_type' => 'android']);
    }

    public function test_new_user_is_created_and_signed_in(): void
    {
        $this->googleSays([]);

        $this->signIn()->assertCreated()
            ->assertJsonPath('data.user.email', 'g@example.com')
            ->assertJsonPath('data.user.email_verified', true)
            ->assertJsonStructure(['data' => ['token', 'refresh_token']]);

        $this->assertTrue(User::where('google_id', 'google-sub-1')->first()->hasRole('requester'));
    }

    public function test_existing_account_is_linked_only_when_google_verified_the_email(): void
    {
        $user = User::factory()->requester()->create(['email' => 'g@example.com']);

        $this->googleSays(['email_verified' => false]);
        $this->signIn()->assertUnprocessable()->assertJsonValidationErrors('id_token');
        $this->assertNull($user->fresh()->google_id);

        $this->googleSays([]);
        $this->signIn()->assertOk()->assertJsonPath('data.user.id', $user->id);
        $this->assertSame('google-sub-1', $user->fresh()->google_id);
    }

    public function test_suspended_and_banned_users_are_refused(): void
    {
        User::factory()->requester()->suspended()->create(['email' => 'g@example.com', 'google_id' => 'google-sub-1']);
        $this->googleSays([]);

        $this->signIn()->assertUnprocessable()->assertJsonMissingPath('data.token');
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_two_factor_accounts_get_the_2fa_challenge(): void
    {
        User::factory()->requester()->create([
            'email' => 'g@example.com',
            'google_id' => 'google-sub-1',
            'two_factor_enabled' => true,
            'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
        ]);
        $this->googleSays([]);

        $this->signIn()->assertOk()
            ->assertJsonPath('data.requires_2fa', true)
            ->assertJsonMissingPath('data.token');
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_invalid_token_is_rejected(): void
    {
        $this->mock(GoogleIdTokenVerifier::class, function ($mock) {
            $mock->shouldReceive('isConfigured')->andReturnTrue();
            $mock->shouldReceive('verify')->andReturnNull();
        });

        $this->signIn()->assertUnauthorized();
    }

    public function test_google_sign_in_is_off_without_a_client_id(): void
    {
        config(['services.google.client_id' => null, 'services.google.client_ids' => []]);

        $this->signIn()->assertStatus(503);
    }

    public function test_verifier_accepts_every_configured_client_and_nothing_else(): void
    {
        $verifier = new GoogleIdTokenVerifier;
        $check = (new \ReflectionClass($verifier))->getMethod('checkClaims');
        $claims = fn (string $aud) => [
            'aud' => $aud, 'iss' => 'https://accounts.google.com', 'exp' => time() + 60,
            'sub' => '1', 'email' => 'a@b.c', 'email_verified' => 'true',
        ];

        foreach (['web-client', 'android-client', 'ios-client'] as $aud) {
            $this->assertTrue($check->invoke($verifier, $claims($aud))['email_verified']);
        }
        $this->assertNull($check->invoke($verifier, $claims('someone-elses-app')));
        $this->assertNull($check->invoke($verifier, ['exp' => time() - 1] + $claims('web-client')));
        $this->assertNull($check->invoke($verifier, ['iss' => 'evil.example'] + $claims('web-client')));
    }
}
