<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\UserRole;
use App\Models\DeviceToken;
use App\Models\User;
use App\Services\FcmService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PushNotificationTest extends TestCase
{
    use RefreshDatabase;

    private const SEND_URL = 'https://fcm.googleapis.com/v1/projects/olujise-test/messages:send';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);

        config(['services.fcm.credentials' => json_encode([
            'type' => 'service_account', 'project_id' => 'olujise-test',
            'client_email' => 'push@olujise-test.iam.gserviceaccount.com',
            'private_key' => 'unused-in-tests',
        ])]);
        // Skip the OAuth exchange: FcmService reuses a cached access token
        Cache::put('fcm:access_token', 'test-oauth-token', 600);
    }

    #[Test]
    public function user_can_register_and_remove_a_device_token(): void
    {
        $user = $this->user();
        $token = $user->createToken('t')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/me/device-tokens', [
            'token' => 'fcm-token-1', 'device_type' => 'android', 'device_name' => 'Pixel',
        ])->assertCreated();

        $this->assertDatabaseHas('device_tokens', ['user_id' => $user->id, 'token' => 'fcm-token-1']);

        $this->withToken($token)->deleteJson('/api/v1/me/device-tokens', ['token' => 'fcm-token-1'])->assertOk();
        $this->assertDatabaseMissing('device_tokens', ['token' => 'fcm-token-1']);
    }

    #[Test]
    public function a_phone_belongs_to_whoever_signed_in_last(): void
    {
        $first = $this->user();
        $second = $this->user();

        $this->withToken($first->createToken('t')->plainTextToken)
            ->postJson('/api/v1/me/device-tokens', ['token' => 'shared-phone', 'device_type' => 'android']);
        $this->app['auth']->forgetGuards();
        $this->withToken($second->createToken('t')->plainTextToken)
            ->postJson('/api/v1/me/device-tokens', ['token' => 'shared-phone', 'device_type' => 'android']);

        $this->assertDatabaseMissing('device_tokens', ['user_id' => $first->id, 'token' => 'shared-phone']);
        $this->assertDatabaseHas('device_tokens', ['user_id' => $second->id, 'token' => 'shared-phone']);
    }

    #[Test]
    public function notifications_are_sent_with_the_fcm_v1_api(): void
    {
        Http::fake([self::SEND_URL => Http::response(['name' => 'projects/olujise-test/messages/1'])]);
        $user = $this->userWithDevice('fcm-token-1');

        app(FcmService::class)->notifyUser($user->id, 'Payment Received', 'Body', ['bid_id' => 'b1', 'amount' => 5250]);

        Http::assertSent(function (Request $request) {
            $m = $request['message'];

            return $request->url() === self::SEND_URL
                && $request->hasHeader('Authorization', 'Bearer test-oauth-token')
                && $m['token'] === 'fcm-token-1'
                && $m['notification']['title'] === 'Payment Received'
                && $m['android']['notification']['channel_id'] === FcmService::ANDROID_CHANNEL
                && $m['data'] === ['bid_id' => 'b1', 'amount' => '5250']; // v1: string values only
        });
    }

    #[Test]
    public function tokens_fcm_reports_as_unregistered_are_deleted(): void
    {
        Http::fake([self::SEND_URL => Http::response([
            'error' => [
                'code' => 404, 'status' => 'NOT_FOUND', 'message' => 'Requested entity was not found.',
                'details' => [['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => 'UNREGISTERED']],
            ],
        ], 404)]);
        $user = $this->userWithDevice('dead-token');

        $result = app(FcmService::class)->sendToUsers([$user->id], 'T', 'B');

        $this->assertSame(['success' => 0, 'failure' => 1], $result);
        $this->assertDatabaseMissing('device_tokens', ['token' => 'dead-token']);
    }

    #[Test]
    public function nothing_is_sent_when_fcm_is_not_configured(): void
    {
        config(['services.fcm.credentials' => null]);
        Http::fake();
        $user = $this->userWithDevice('fcm-token-1');

        app(FcmService::class)->sendToUsers([$user->id], 'T', 'B');

        Http::assertNothingSent();
        $this->assertDatabaseHas('device_tokens', ['token' => 'fcm-token-1']);
    }

    private function user(): User
    {
        $u = User::factory()->requester()->create();
        $u->assignRole(UserRole::Requester);

        return $u;
    }

    private function userWithDevice(string $token): User
    {
        $user = $this->user();
        DeviceToken::create(['user_id' => $user->id, 'token' => $token, 'device_type' => 'android', 'last_used_at' => now()]);

        return $user;
    }
}
