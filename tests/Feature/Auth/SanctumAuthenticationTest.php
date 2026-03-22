<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SanctumAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_request_returns_401(): void
    {
        $response = $this->getJson('/api/v1/appointments');

        $response->assertStatus(401);
        $response->assertJsonStructure([
            'type',
            'title',
            'status',
            'detail',
        ]);
        $response->assertJson([
            'type' => 'https://api.keyloop.com/errors/unauthorized',
            'status' => 401,
        ]);
    }

    public function test_authenticated_request_with_valid_token_succeeds(): void
    {
        $user = User::factory()->create(['role' => 'customer']);
        $token = $user->createToken('test-token')->plainTextToken;

        $response = $this->withToken($token)
            ->getJson('/api/v1/appointments');

        $response->assertStatus(200);
    }

    public function test_invalid_token_returns_401(): void
    {
        $response = $this->withToken('invalid-token-here')
            ->getJson('/api/v1/appointments');

        $response->assertStatus(401);
    }

    public function test_user_role_defaults_to_customer(): void
    {
        $user = User::factory()->create();

        $this->assertEquals('customer', $user->role);
    }

    public function test_user_uuid_is_auto_generated(): void
    {
        $user = User::factory()->create();

        $this->assertNotNull($user->uuid);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
            $user->uuid
        );
    }

    public function test_token_creation_works(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-token');

        $this->assertNotNull($token->plainTextToken);
        $this->assertStringContainsString('|', $token->plainTextToken);
    }

    public function test_role_helper_methods_work(): void
    {
        $customer = User::factory()->customer()->create();
        $advisor = User::factory()->serviceAdvisor()->create();

        $this->assertTrue($customer->isCustomer());
        $this->assertFalse($customer->isServiceAdvisor());
        $this->assertTrue($customer->hasRole('customer'));

        $this->assertTrue($advisor->isServiceAdvisor());
        $this->assertFalse($advisor->isCustomer());
        $this->assertTrue($advisor->hasRole('service_advisor'));
    }
}
