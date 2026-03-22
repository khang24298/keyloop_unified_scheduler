<?php

namespace Tests\Feature\Security;

use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Dealership;
use App\Models\ServiceBay;
use App\Models\ServiceType;
use App\Models\Technician;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class SecurityAuditTest extends TestCase
{
    use RefreshDatabase;

    private Dealership $dealership;

    private ServiceType $serviceType;

    private Technician $technician;

    private ServiceBay $bay;

    private Customer $customer;

    private Vehicle $vehicle;

    private User $advisorUser;

    private User $customerUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dealership = Dealership::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Test Dealership',
            'address' => '1 Main St',
            'city' => 'Testville',
            'phone' => '+1-555-0000',
            'timezone' => 'UTC',
        ]);

        $this->serviceType = ServiceType::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Oil Change',
            'description' => 'Oil change',
            'estimated_duration_minutes' => 60,
        ]);

        $this->technician = Technician::create([
            'uuid' => (string) Str::uuid(),
            'dealership_id' => $this->dealership->id,
            'first_name' => 'Jane',
            'last_name' => 'Tech',
            'email' => 'jane@test.com',
            'status' => 'active',
        ]);
        $this->technician->specializations()->attach($this->serviceType->id);

        $this->bay = ServiceBay::create([
            'uuid' => (string) Str::uuid(),
            'dealership_id' => $this->dealership->id,
            'name' => 'Bay 1',
            'bay_type' => 'standard',
            'status' => 'active',
        ]);

        $this->customerUser = User::factory()->create(['role' => 'customer']);
        $this->customer = Customer::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $this->customerUser->id,
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'john@test.com',
            'phone' => '+1-555-1234',
        ]);
        $this->vehicle = Vehicle::create([
            'uuid' => (string) Str::uuid(),
            'customer_id' => $this->customer->id,
            'vin' => 'ABCDEFGH12345678A',
            'make' => 'Toyota',
            'model' => 'Camry',
            'year' => 2020,
        ]);

        $this->advisorUser = User::factory()->create(['role' => 'service_advisor']);
    }

    private function createAppointment(): Appointment
    {
        $start = now()->addDay()->setTime(9, 0)->utc();

        return Appointment::create([
            'uuid' => (string) Str::uuid(),
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'dealership_id' => $this->dealership->id,
            'service_type_id' => $this->serviceType->id,
            'technician_id' => $this->technician->id,
            'service_bay_id' => $this->bay->id,
            'scheduled_start_at' => $start,
            'scheduled_end_at' => $start->copy()->addMinutes(60),
            'status' => 'pending',
        ]);
    }

    public function test_appointment_response_does_not_expose_integer_id(): void
    {
        $appointment = $this->createAppointment();

        $this->actingAs($this->advisorUser)
            ->getJson("/api/v1/appointments/{$appointment->uuid}")
            ->assertStatus(200)
            ->assertJsonMissingPath('data.id');
    }

    public function test_customer_response_does_not_expose_integer_id(): void
    {
        $this->actingAs($this->customerUser)
            ->getJson("/api/v1/customers/{$this->customer->uuid}")
            ->assertStatus(200)
            ->assertJsonMissingPath('data.id');
    }

    public function test_vehicle_list_response_does_not_expose_integer_id(): void
    {
        $this->actingAs($this->customerUser)
            ->getJson("/api/v1/customers/{$this->customer->uuid}/vehicles")
            ->assertStatus(200)
            ->assertJsonMissingPath('data.0.id');
    }

    public function test_store_appointment_request_rejects_wrong_customer(): void
    {
        $otherUser = User::factory()->create(['role' => 'customer']);
        $otherCustomer = Customer::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $otherUser->id,
            'first_name' => 'Other',
            'last_name' => 'Person',
            'email' => 'other@test.com',
            'phone' => '+1-555-9999',
        ]);

        // Customer tries to book for a different customer_uuid
        $this->actingAs($this->customerUser)
            ->postJson('/api/v1/appointments', [
                'customer_uuid' => $otherCustomer->uuid,
                'vehicle_uuid' => $this->vehicle->uuid,
                'service_type_uuid' => $this->serviceType->uuid,
                'technician_uuid' => $this->technician->uuid,
                'service_bay_uuid' => $this->bay->uuid,
                'scheduled_start_at' => now()->addDay()->setTime(9, 0)->toIso8601String(),
            ])
            ->assertStatus(403);
    }

    public function test_appointment_policy_blocks_customer_from_viewing_others(): void
    {
        $appointment = $this->createAppointment();

        $otherUser = User::factory()->create(['role' => 'customer']);
        Customer::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $otherUser->id,
            'first_name' => 'Other',
            'last_name' => 'Person',
            'email' => 'other2@test.com',
            'phone' => '+1-555-8888',
        ]);

        $this->actingAs($otherUser)
            ->getJson("/api/v1/appointments/{$appointment->uuid}")
            ->assertStatus(403);
    }

    public function test_appointment_policy_blocks_customer_from_confirming(): void
    {
        $appointment = $this->createAppointment();

        $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/confirm")
            ->assertStatus(403);
    }

    public function test_post_appointments_rate_limited_after_30_requests(): void
    {
        $payload = [
            'customer_uuid' => $this->customer->uuid,
            'vehicle_uuid' => $this->vehicle->uuid,
            'service_type_uuid' => $this->serviceType->uuid,
            'technician_uuid' => $this->technician->uuid,
            'service_bay_uuid' => $this->bay->uuid,
            'scheduled_start_at' => now()->addDay()->setTime(9, 0)->toIso8601String(),
        ];

        for ($i = 0; $i < 30; $i++) {
            $this->actingAs($this->advisorUser)
                ->postJson('/api/v1/appointments', $payload);
        }

        $this->actingAs($this->advisorUser)
            ->postJson('/api/v1/appointments', $payload)
            ->assertStatus(429);
    }
}
