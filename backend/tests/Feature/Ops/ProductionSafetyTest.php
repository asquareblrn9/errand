<?php

namespace Tests\Feature\Ops;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductionSafetyTest extends TestCase
{
    use RefreshDatabase;

    private function asProduction(): void
    {
        $this->app['env'] = 'production';
    }

    public function test_flutterwave_webhook_rejected_in_production_without_secret_hash(): void
    {
        config(['services.flutterwave.secret_hash' => null]);
        $this->asProduction();

        $this->postJson('/api/v1/payments/webhook/flutterwave', ['event' => 'charge.completed', 'data' => []])
            ->assertStatus(503);
    }

    public function test_paystack_webhook_rejected_in_production_without_secret_key(): void
    {
        config(['services.paystack.secret_key' => '']);
        $this->asProduction();

        $this->postJson('/api/v1/payments/webhook/paystack', ['event' => 'charge.success', 'data' => []])
            ->assertStatus(503);
    }

    public function test_cors_origins_come_from_env_list(): void
    {
        $origins = config('cors.allowed_origins');

        $this->assertIsArray($origins);
        $this->assertNotContains('*', $origins);
    }
}
