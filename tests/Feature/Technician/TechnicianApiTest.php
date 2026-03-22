<?php

namespace Tests\Feature\Technician;

use App\Models\Dealership;
use App\Models\ServiceType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class TechnicianApiTest extends TestCase
{
    use RefreshDatabase;

    private Dealership $dealership;
    private ServiceType $serviceType;
    private User $advisor;
    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dealership = Dealership::create([
            'uuid'     => (string) Str::uuid(),
            'name'     => 'Test Dealership',
            'address'  => '1 Main St',
            'city'     => 'Testville',
            'phone'    => '+1-555-0000',
            'timezone' => 'UTC',
        ]);

        $this->serviceType = ServiceType::create([
            'uuid'                       => (string) Str::uuid(),
            'name'                       => 'Oil Change',
            'description'                => 'Oil change service',
            'estimated_duration_minutes' => 60,
        ]);

        $this->advisor  = User::factory()->create(['role' => 'service_advisor']);
        $this->customer = User::factory()->create(['role' => 'customer']);
    }

    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'dealership_uuid'       => $this->dealership->uuid,
            'first_name'            => 'Alice',
            'last_name'             => 'Wrench',
            'email'                 => 'alice@test.com',
            'phone'                 => '+1-555-1234',
            'password'              => 'secret1234',
            'password_confirmation' => 'secret1234',
            'status'                => 'active',
            'specialization_uuids'  => [$this->serviceType->uuid],
        ], $overrides);
    }

    // ── Happy path ────────────────────────────────────────────

    public function test_service_advisor_can_register_technician(): void
    {
        $response = $this->actingAs($this->advisor)
            ->postJson('/api/v1/technicians', $this->validPayload());

        $response->assertStatus(201)
            ->assertJsonPath('data.uuid', fn ($v) => is_string($v))
            ->assertJsonPath('data.first_name', 'Alice')
            ->assertJsonPath('data.last_name', 'Wrench')
            ->assertJsonPath('data.full_name', 'Alice Wrench')
            ->assertJsonPath('data.email', 'alice@test.com')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.dealership.uuid', $this->dealership->uuid)
            ->assertJsonCount(1, 'data.specializations')
            ->assertJsonPath('data.specializations.0.uuid', $this->serviceType->uuid);
    }

    public function test_technician_registered_without_specializations(): void
    {
        $response = $this->actingAs($this->advisor)
            ->postJson('/api/v1/technicians', $this->validPayload([
                'specialization_uuids' => [],
            ]));

        $response->assertStatus(201)
            ->assertJsonCount(0, 'data.specializations');
    }

    public function test_technician_registered_with_on_leave_status(): void
    {
        $response = $this->actingAs($this->advisor)
            ->postJson('/api/v1/technicians', $this->validPayload([
                'email'                 => 'carol@test.com',
                'password_confirmation' => 'secret1234',
                'status'                => 'on_leave',
            ]));

        $response->assertStatus(201)
            ->assertJsonPath('data.status', 'on_leave');
    }

    public function test_technician_can_login_with_registered_credentials(): void
    {
        $this->actingAs($this->advisor)
            ->postJson('/api/v1/technicians', $this->validPayload());

        $response = $this->postJson('/api/v1/login', [
            'email'    => 'alice@test.com',
            'password' => 'secret1234',
        ]);

        $response->assertStatus(200);
    }

    public function test_technician_user_has_technician_role(): void
    {
        $this->actingAs($this->advisor)
            ->postJson('/api/v1/technicians', $this->validPayload());

        $user = User::where('email', 'alice@test.com')->firstOrFail();
        $this->assertEquals('technician', $user->role);
    }

    public function test_technician_has_user_id_fk(): void
    {
        $this->actingAs($this->advisor)
            ->postJson('/api/v1/technicians', $this->validPayload());

        $user = User::where('email', 'alice@test.com')->firstOrFail();
        $this->assertDatabaseHas('technicians', [
            'email'   => 'alice@test.com',
            'user_id' => $user->id,
        ]);
    }

    // ── Authorization ─────────────────────────────────────────

    public function test_unauthenticated_request_returns_401(): void
    {
        $this->postJson('/api/v1/technicians', $this->validPayload())
            ->assertStatus(401);
    }

    public function test_customer_role_returns_403(): void
    {
        $this->actingAs($this->customer)
            ->postJson('/api/v1/technicians', $this->validPayload())
            ->assertStatus(403);
    }

    // ── Validation ────────────────────────────────────────────

    public function test_missing_required_fields_returns_422(): void
    {
        $this->actingAs($this->advisor)
            ->postJson('/api/v1/technicians', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['dealership_uuid', 'first_name', 'last_name', 'email', 'phone', 'password']);
    }

    public function test_unknown_dealership_uuid_returns_422(): void
    {
        $this->actingAs($this->advisor)
            ->postJson('/api/v1/technicians', $this->validPayload([
                'dealership_uuid' => (string) Str::uuid(),
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['dealership_uuid']);
    }

    public function test_duplicate_email_returns_422(): void
    {
        $this->actingAs($this->advisor)
            ->postJson('/api/v1/technicians', $this->validPayload());

        $this->actingAs($this->advisor)
            ->postJson('/api/v1/technicians', $this->validPayload([
                'first_name' => 'Bob',
                'last_name'  => 'Smith',
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);
    }

    public function test_password_mismatch_returns_422(): void
    {
        $this->actingAs($this->advisor)
            ->postJson('/api/v1/technicians', $this->validPayload([
                'password_confirmation' => 'different_password',
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['password']);
    }

    public function test_unknown_specialization_uuid_returns_422(): void
    {
        $this->actingAs($this->advisor)
            ->postJson('/api/v1/technicians', $this->validPayload([
                'specialization_uuids' => [(string) Str::uuid()],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['specialization_uuids.0']);
    }

    public function test_invalid_status_returns_422(): void
    {
        $this->actingAs($this->advisor)
            ->postJson('/api/v1/technicians', $this->validPayload([
                'email'  => 'dave@test.com',
                'status' => 'retired',
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);
    }
}
