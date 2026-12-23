<?php

namespace Tests\Feature\Auth;

use App\Models\RefreshToken;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RefreshCookieTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        // JSON test requests only carry cookies with credentials on
        $this->withCredentials();
    }

    private function makeUser(): User
    {
        return User::factory()->create([
            'email' => 'cookie@example.com',
            'password' => 'Password1!',
        ]);
    }

    public function test_register_returns_a_refresh_token(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'first_name' => 'Ada',
            'last_name' => 'Obi',
            'date_of_birth' => '1995-04-12',
            'email' => 'ada@example.com',
            'phone' => '+2348012340000',
            'password' => 'Password1!',
            'password_confirmation' => 'Password1!',
            'role' => 'requester',
        ])->assertCreated()->assertJsonStructure(['data' => ['token', 'refresh_token']]);

        $this->assertSame(1, RefreshToken::count());
    }

    public function test_body_transport_is_unchanged_for_mobile(): void
    {
        $this->makeUser();

        $res = $this->postJson('/api/v1/auth/login', ['login' => 'cookie@example.com', 'password' => 'Password1!'])
            ->assertOk()
            ->assertJsonStructure(['data' => ['token', 'refresh_token']]);

        $res->assertCookieMissing('olujise_refresh');
    }

    public function test_cookie_transport_moves_refresh_token_into_httponly_cookie(): void
    {
        $this->makeUser();

        $res = $this->withHeader('X-Auth-Transport', 'cookie')
            ->postJson('/api/v1/auth/login', ['login' => 'cookie@example.com', 'password' => 'Password1!'])
            ->assertOk()
            ->assertJsonMissingPath('data.refresh_token')
            ->assertJsonStructure(['data' => ['token']]);

        $cookie = collect($res->headers->getCookies())->firstWhere(fn ($c) => $c->getName() === 'olujise_refresh');
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertSame('/api/v1/auth', $cookie->getPath());

        // Refresh with only the cookie: rotates and sets a new cookie
        $refresh = $this->withHeader('X-Auth-Transport', 'cookie')
            ->withUnencryptedCookie('olujise_refresh', $cookie->getValue())
            ->postJson('/api/v1/auth/refresh')
            ->assertOk()
            ->assertJsonMissingPath('data.refresh_token');

        $new = collect($refresh->headers->getCookies())->firstWhere(fn ($c) => $c->getName() === 'olujise_refresh');
        $this->assertNotSame($cookie->getValue(), $new->getValue());
    }

    public function test_refresh_without_token_is_422_and_dead_cookie_is_cleared(): void
    {
        $this->postJson('/api/v1/auth/refresh')->assertStatus(422);

        $res = $this->withUnencryptedCookie('olujise_refresh', 'not-a-real-token')
            ->postJson('/api/v1/auth/refresh')
            ->assertStatus(401);

        $cleared = collect($res->headers->getCookies())->firstWhere(fn ($c) => $c->getName() === 'olujise_refresh');
        $this->assertNotNull($cleared);
        $this->assertTrue($cleared->isCleared());
    }

    public function test_logout_revokes_cookie_refresh_family(): void
    {
        $this->makeUser();

        $login = $this->withHeader('X-Auth-Transport', 'cookie')
            ->postJson('/api/v1/auth/login', ['login' => 'cookie@example.com', 'password' => 'Password1!']);
        $access = $login->json('data.token');
        $cookie = collect($login->headers->getCookies())->firstWhere(fn ($c) => $c->getName() === 'olujise_refresh');

        $this->withToken($access)
            ->withUnencryptedCookie('olujise_refresh', $cookie->getValue())
            ->postJson('/api/v1/auth/logout')
            ->assertOk();

        $this->assertSame(0, RefreshToken::whereNull('revoked_at')->count());
    }
}
