<?php

namespace Tests\Feature\Customer;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerApiTest extends TestCase
{
    use RefreshDatabase;

    // ── POST /api/v1/customers ────────────────────────────────

    public function test_register_customer_returns_201_with_resource(): void
    {
        $payload = [
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'john.doe@example.com',
            'phone' => '+1-555-0123',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ];

        $response = $this->postJson('/api/v1/customers', $payload);

        $response->assertStatus(201)
            ->assertJsonStructure(['data' => ['uuid', 'first_name', 'last_name', 'email', 'phone', 'created_at', 'updated_at']])
            ->assertJsonPath('data.email', 'john.doe@example.com');

        $this->assertArrayNotHasKey('id', $response->json('data'));
        
        // Verify user account was created
        $this->assertDatabaseHas('users', [
            'email' => 'john.doe@example.com',
            'role' => 'customer',
        ]);
    }

    public function test_register_customer_missing_email_returns_422(): void
    {
        $response = $this->postJson('/api/v1/customers', [
            'first_name' => 'John',
            'last_name' => 'Doe',
            'phone' => '+1-555-0123',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('errors.email.0', fn ($v) => str_contains($v, 'required'));
    }

    public function test_register_customer_invalid_email_returns_422(): void
    {
        $response = $this->postJson('/api/v1/customers', [
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'not-an-email',
            'phone' => '+1-555-0123',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['email']);
    }

    public function test_register_customer_duplicate_email_returns_422(): void
    {
        Customer::factory()->create(['email' => 'taken@example.com']);

        $response = $this->postJson('/api/v1/customers', [
            'first_name' => 'Jane',
            'last_name' => 'Smith',
            'email' => 'taken@example.com',
            'phone' => '+1-555-0456',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['email']);
    }

    public function test_register_customer_response_does_not_contain_id(): void
    {
        $response = $this->postJson('/api/v1/customers', [
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'john@example.com',
            'phone' => '+1-555-0123',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertStatus(201);
        $this->assertArrayNotHasKey('id', $response->json('data'));
    }

    public function test_register_customer_requires_password(): void
    {
        $response = $this->postJson('/api/v1/customers', [
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'john@example.com',
            'phone' => '+1-555-0123',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['password']);
    }

    public function test_register_customer_password_must_be_confirmed(): void
    {
        $response = $this->postJson('/api/v1/customers', [
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'john@example.com',
            'phone' => '+1-555-0123',
            'password' => 'password123',
            'password_confirmation' => 'different',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['password']);
    }

    public function test_register_customer_password_minimum_8_characters(): void
    {
        $response = $this->postJson('/api/v1/customers', [
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'john@example.com',
            'phone' => '+1-555-0123',
            'password' => 'short',
            'password_confirmation' => 'short',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['password']);
    }

    public function test_registered_customer_can_login(): void
    {
        // Register customer
        $this->postJson('/api/v1/customers', [
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'john@example.com',
            'phone' => '+1-555-0123',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        // Login with credentials
        $response = $this->postJson('/api/v1/login', [
            'email' => 'john@example.com',
            'password' => 'password123',
        ]);

        $response->assertStatus(200)
            ->assertJsonStructure(['data' => ['token', 'user']]);
    }

    // ── GET /api/v1/customers/{uuid} ──────────────────────────

    public function test_get_own_profile_returns_200(): void
    {
        $user = User::factory()->create(['role' => 'customer']);
        $customer = Customer::factory()->create(['user_id' => $user->id]);

        $response = $this->actingAs($user)
            ->getJson("/api/v1/customers/{$customer->uuid}");

        $response->assertStatus(200)
            ->assertJsonPath('data.uuid', $customer->uuid);
    }

    public function test_customer_cannot_access_another_customers_profile(): void
    {
        $otherCustomer = Customer::factory()->create();
        $user = User::factory()->create(['role' => 'customer']); // different uuid

        $response = $this->actingAs($user)
            ->getJson("/api/v1/customers/{$otherCustomer->uuid}");

        $response->assertStatus(403);
    }

    public function test_service_advisor_can_access_any_profile(): void
    {
        $customer = Customer::factory()->create();
        $advisor = User::factory()->serviceAdvisor()->create();

        $response = $this->actingAs($advisor)
            ->getJson("/api/v1/customers/{$customer->uuid}");

        $response->assertStatus(200)
            ->assertJsonPath('data.uuid', $customer->uuid);
    }

    public function test_get_nonexistent_customer_returns_404(): void
    {
        $advisor = User::factory()->serviceAdvisor()->create();

        $response = $this->actingAs($advisor)
            ->getJson('/api/v1/customers/00000000-0000-0000-0000-000000000000');

        $response->assertStatus(404);
    }

    // ── PATCH /api/v1/customers/{uuid} ────────────────────────

    public function test_update_customer_phone_returns_200(): void
    {
        $user = User::factory()->create(['role' => 'customer']);
        $customer = Customer::factory()->create(['user_id' => $user->id]);

        $response = $this->actingAs($user)
            ->patchJson("/api/v1/customers/{$customer->uuid}", ['phone' => '+1-999-9999']);

        $response->assertStatus(200)
            ->assertJsonPath('data.phone', '+1-999-9999');
    }

    public function test_update_customer_email_is_ignored(): void
    {
        $user = User::factory()->create(['role' => 'customer']);
        $customer = Customer::factory()->create(['user_id' => $user->id, 'email' => 'original@example.com']);

        $response = $this->actingAs($user)
            ->patchJson("/api/v1/customers/{$customer->uuid}", [
                'email' => 'changed@example.com',
                'phone' => '+1-999-9999',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.email', 'original@example.com');
    }

    public function test_customer_cannot_update_another_customers_profile(): void
    {
        $otherCustomer = Customer::factory()->create();
        $user = User::factory()->create(['role' => 'customer']); // different uuid

        $response = $this->actingAs($user)
            ->patchJson("/api/v1/customers/{$otherCustomer->uuid}", ['phone' => '+1-999-9999']);

        $response->assertStatus(403);
    }

    public function test_service_advisor_can_update_any_customer(): void
    {
        $customer = Customer::factory()->create();
        $advisor = User::factory()->serviceAdvisor()->create();

        $response = $this->actingAs($advisor)
            ->patchJson("/api/v1/customers/{$customer->uuid}", ['first_name' => 'Updated']);

        $response->assertStatus(200)
            ->assertJsonPath('data.first_name', 'Updated');
    }

    public function test_update_soft_deleted_customer_returns_404(): void
    {
        $customer = Customer::factory()->create();
        $customer->delete();

        $advisor = User::factory()->serviceAdvisor()->create();

        $response = $this->actingAs($advisor)
            ->patchJson("/api/v1/customers/{$customer->uuid}", ['phone' => '+1-999-9999']);

        $response->assertStatus(404);
    }
}
