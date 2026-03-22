<?php

namespace Tests\Feature\Vehicle;

use App\Models\Customer;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VehicleApiTest extends TestCase
{
    use RefreshDatabase;

    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'vin' => '1HGBH41JXMN109186',
            'make' => 'Honda',
            'model' => 'Civic',
            'year' => 2021,
            'license_plate' => 'ABC-1234',
        ], $overrides);
    }

    // ── POST /api/v1/customers/{uuid}/vehicles ────────────────

    public function test_customer_adds_vehicle_returns_201(): void
    {
        $user = User::factory()->create(['role' => 'customer']);
        $customer = Customer::factory()->create(['user_id' => $user->id]);

        $response = $this->actingAs($user)
            ->postJson("/api/v1/customers/{$customer->uuid}/vehicles", $this->validPayload());

        $response->assertStatus(201)
            ->assertJsonStructure(['data' => ['uuid', 'vin', 'make', 'model', 'year', 'license_plate', 'created_at']]);
    }

    public function test_vin_is_stored_uppercase(): void
    {
        $user = User::factory()->create(['role' => 'customer']);
        $customer = Customer::factory()->create(['user_id' => $user->id]);

        $response = $this->actingAs($user)
            ->postJson("/api/v1/customers/{$customer->uuid}/vehicles", $this->validPayload(['vin' => '1hgbh41jxmn109186']));

        $response->assertStatus(201)
            ->assertJsonPath('data.vin', '1HGBH41JXMN109186');
    }

    public function test_duplicate_vin_returns_422(): void
    {
        $user = User::factory()->create(['role' => 'customer']);
        $customer = Customer::factory()->create(['user_id' => $user->id]);
        Vehicle::factory()->for($customer)->create(['vin' => '1HGBH41JXMN109186']);

        $response = $this->actingAs($user)
            ->postJson("/api/v1/customers/{$customer->uuid}/vehicles", $this->validPayload());

        $response->assertStatus(422)->assertJsonValidationErrors(['vin']);
    }

    public function test_invalid_vin_returns_422(): void
    {
        $user = User::factory()->create(['role' => 'customer']);
        $customer = Customer::factory()->create(['user_id' => $user->id]);

        // Too short
        $this->actingAs($user)
            ->postJson("/api/v1/customers/{$customer->uuid}/vehicles", $this->validPayload(['vin' => '1HGBH41JX']))
            ->assertStatus(422)->assertJsonValidationErrors(['vin']);

        // Contains invalid char O
        $this->actingAs($user)
            ->postJson("/api/v1/customers/{$customer->uuid}/vehicles", $this->validPayload(['vin' => '1HGBH41JXON109186']))
            ->assertStatus(422)->assertJsonValidationErrors(['vin']);
    }

    public function test_year_out_of_range_returns_422(): void
    {
        $user = User::factory()->create(['role' => 'customer']);
        $customer = Customer::factory()->create(['user_id' => $user->id]);

        $this->actingAs($user)
            ->postJson("/api/v1/customers/{$customer->uuid}/vehicles", $this->validPayload(['year' => 1800]))
            ->assertStatus(422)->assertJsonValidationErrors(['year']);

        $this->actingAs($user)
            ->postJson("/api/v1/customers/{$customer->uuid}/vehicles", $this->validPayload(['year' => date('Y') + 5]))
            ->assertStatus(422)->assertJsonValidationErrors(['year']);
    }

    public function test_customer_cannot_add_vehicle_to_another_customer(): void
    {
        $other = Customer::factory()->create();
        $user = User::factory()->create(['role' => 'customer']); // different uuid

        $this->actingAs($user)
            ->postJson("/api/v1/customers/{$other->uuid}/vehicles", $this->validPayload())
            ->assertStatus(403);
    }

    public function test_service_advisor_can_add_vehicle_to_any_customer(): void
    {
        $customer = Customer::factory()->create();
        $advisor = User::factory()->serviceAdvisor()->create();

        $this->actingAs($advisor)
            ->postJson("/api/v1/customers/{$customer->uuid}/vehicles", $this->validPayload())
            ->assertStatus(201);
    }

    public function test_add_vehicle_to_soft_deleted_customer_returns_404(): void
    {
        $customer = Customer::factory()->create();
        $customer->delete();
        $advisor = User::factory()->serviceAdvisor()->create();

        $this->actingAs($advisor)
            ->postJson("/api/v1/customers/{$customer->uuid}/vehicles", $this->validPayload())
            ->assertStatus(404);
    }

    public function test_response_does_not_contain_id_or_customer_id(): void
    {
        $user = User::factory()->create(['role' => 'customer']);
        $customer = Customer::factory()->create(['user_id' => $user->id]);

        $response = $this->actingAs($user)
            ->postJson("/api/v1/customers/{$customer->uuid}/vehicles", $this->validPayload());

        $response->assertStatus(201);
        $this->assertArrayNotHasKey('id', $response->json('data'));
        $this->assertArrayNotHasKey('customer_id', $response->json('data'));
    }

    // ── GET /api/v1/customers/{uuid}/vehicles ─────────────────

    public function test_customer_lists_own_vehicles_returns_200(): void
    {
        $user = User::factory()->create(['role' => 'customer']);
        $customer = Customer::factory()->create(['user_id' => $user->id]);
        Vehicle::factory()->for($customer)->count(2)->create();

        $response = $this->actingAs($user)
            ->getJson("/api/v1/customers/{$customer->uuid}/vehicles");

        $response->assertStatus(200)
            ->assertJsonCount(2, 'data');
    }

    public function test_customer_cannot_list_another_customers_vehicles(): void
    {
        $other = Customer::factory()->create();
        $user = User::factory()->create(['role' => 'customer']);

        $this->actingAs($user)
            ->getJson("/api/v1/customers/{$other->uuid}/vehicles")
            ->assertStatus(403);
    }

    public function test_service_advisor_can_list_any_customers_vehicles(): void
    {
        $customer = Customer::factory()->create();
        $advisor = User::factory()->serviceAdvisor()->create();
        Vehicle::factory()->for($customer)->create();

        $this->actingAs($advisor)
            ->getJson("/api/v1/customers/{$customer->uuid}/vehicles")
            ->assertStatus(200);
    }

    public function test_list_vehicles_for_soft_deleted_customer_returns_404(): void
    {
        $customer = Customer::factory()->create();
        $customer->delete();
        $advisor = User::factory()->serviceAdvisor()->create();

        $this->actingAs($advisor)
            ->getJson("/api/v1/customers/{$customer->uuid}/vehicles")
            ->assertStatus(404);
    }
}
