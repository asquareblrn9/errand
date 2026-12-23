<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class AdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    #[Test]
    public function admin_can_view_dashboard(): void
    {
        $admin = $this->createAdmin();
        $token = $admin->createToken('test')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/admin/dashboard')
            ->assertOk()
            ->assertJsonStructure(['data' => ['stats' => [['key', 'label', 'value']], 'rates' => ['completion_rate', 'escrow_held']]]);
    }

    #[Test]
    public function admin_can_list_and_filter_audit_logs(): void
    {
        $admin = $this->createAdmin();
        \App\Models\AuditLog::create(['user_id' => $admin->id, 'action' => 'user.login', 'model_type' => User::class, 'model_id' => $admin->id, 'ip_address' => '10.0.0.1']);
        \App\Models\AuditLog::create(['user_id' => $admin->id, 'action' => 'payment.completed', 'model_type' => User::class, 'model_id' => $admin->id]);
        $token = $admin->createToken('test')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/admin/audit-logs')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonStructure(['data' => [['id', 'action', 'user', 'ip_address', 'created_at']], 'meta' => ['total']]);

        $this->withToken($token)->getJson('/api/v1/admin/audit-logs?action=user.')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.action', 'user.login');

        $requester = User::factory()->requester()->create();
        $requester->assignRole('requester');
        $this->app['auth']->forgetGuards();
        $this->withToken($requester->createToken('t')->plainTextToken)
            ->getJson('/api/v1/admin/audit-logs')->assertForbidden();
    }

    #[Test]
    public function broadcast_succeeds_and_is_audited(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $admin = $this->createAdmin();
        User::factory()->requester()->create();

        $this->withToken($admin->createToken('t')->plainTextToken)
            ->postJson('/api/v1/admin/notifications/send', [
                'title' => 'Hi', 'message' => 'Hello all', 'channel' => 'push', 'target' => 'all',
            ])->assertOk();

        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.broadcast', 'user_id' => $admin->id]);
    }

    #[Test]
    public function suspension_audit_records_the_admin_as_actor(): void
    {
        $admin = $this->createAdmin();
        $target = User::factory()->requester()->create();

        $this->withToken($admin->createToken('t')->plainTextToken)
            ->putJson("/api/v1/admin/users/{$target->id}/suspend")->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.user_suspended',
            'user_id' => $admin->id,
            'model_id' => $target->id,
        ]);
    }

    #[Test]
    public function admin_can_list_users(): void
    {
        $admin = $this->createAdmin();
        User::factory()->requester()->create(['email_verified_at' => now()]);
        User::factory()->errander()->create(['email_verified_at' => now()]);

        $token = $admin->createToken('test')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/admin/users')
            ->assertOk();
    }

    #[Test]
    public function admin_can_suspend_user(): void
    {
        $admin = $this->createAdmin();
        $user = User::factory()->requester()->create([
            'status' => UserStatus::Active, 'email_verified_at' => now(),
        ]);

        $token = $admin->createToken('test')->plainTextToken;

        $this->withToken($token)->putJson("/api/v1/admin/users/{$user->id}/suspend")
            ->assertOk();

        $this->assertDatabaseHas('users', ['id' => $user->id, 'status' => 'suspended']);
    }

    #[Test]
    public function admin_can_ban_user(): void
    {
        $admin = $this->createAdmin();
        $user = User::factory()->requester()->create([
            'status' => UserStatus::Active, 'email_verified_at' => now(),
        ]);

        $token = $admin->createToken('test')->plainTextToken;

        $this->withToken($token)->putJson("/api/v1/admin/users/{$user->id}/ban", ['reason' => 'Fraud'])
            ->assertOk();

        $this->assertDatabaseHas('users', ['id' => $user->id, 'status' => 'banned']);
    }

    #[Test]
    public function non_admin_cannot_access_admin_routes(): void
    {
        $user = User::factory()->requester()->create(['email_verified_at' => now()]);
        $user->assignRole('requester');
        $token = $user->createToken('test')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/admin/dashboard')->assertForbidden();
        $this->withToken($token)->getJson('/api/v1/admin/users')->assertForbidden();
    }

    private function createAdmin(): User
    {
        $u = User::factory()->admin()->create([
            'email_verified_at' => now(), 'phone_verified_at' => now(),
        ]);
        $u->assignRole('admin');
        return $u;
    }
}
