<?php

namespace Tests\Feature\Appointment;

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

class PendingAppointmentsTest extends TestCase
{
    use RefreshDatabase;

    private Dealership $dealership;

    private ServiceType $serviceType;

    private Technician $technician;

    private ServiceBay $bay;

    private Customer $customer;

    private Vehicle $vehicle;

    private User $customerUser;

    private User $advisor;

    private User $techUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dealership = Dealership::create([
            'uuid' => (string) Str::uuid(), 'name' => 'Test Dealership',
            'address' => '1 Main St', 'city' => 'Testville',
            'phone' => '+1-555-0000', 'timezone' => 'UTC',
        ]);

        $this->serviceType = ServiceType::create([
            'uuid' => (string) Str::uuid(), 'name' => 'Oil Change',
            'description' => 'Oil change', 'estimated_duration_minutes' => 60,
        ]);

        $this->technician = Technician::create([
            'uuid' => (string) Str::uuid(), 'dealership_id' => $this->dealership->id,
            'first_name' => 'Jane', 'last_name' => 'Tech',
            'email' => 'jane@test.com', 'status' => 'active',
        ]);
        $this->technician->specializations()->attach($this->serviceType->id);

        $this->bay = ServiceBay::create([
            'uuid' => (string) Str::uuid(), 'dealership_id' => $this->dealership->id,
            'name' => 'Bay 1', 'bay_type' => 'general', 'status' => 'active',
        ]);

        $this->customerUser = User::factory()->create(['role' => 'customer']);
        $this->customer = Customer::factory()->create(['user_id' => $this->customerUser->id]);
        $this->vehicle = Vehicle::factory()->for($this->customer)->create();
        $this->advisor = User::factory()->serviceAdvisor()->create();

        $this->techUser = User::factory()->create(['role' => 'technician']);
        $this->techUser->technician()->save($this->technician);
    }

    private function bookAt(int $hour): void
    {
        $this->actingAs($this->customerUser)
            ->postJson('/api/v1/appointments', [
                'customer_uuid' => $this->customer->uuid,
                'vehicle_uuid' => $this->vehicle->uuid,
                'service_type_uuid' => $this->serviceType->uuid,
                'technician_uuid' => $this->technician->uuid,
                'service_bay_uuid' => $this->bay->uuid,
                'scheduled_start_at' => now()->addDay()->setTime($hour, 0)->toIso8601String(),
            ]);
    }

    public function test_service_advisor_sees_all_pending(): void
    {
        $this->bookAt(9);
        $this->bookAt(11);

        $this->actingAs($this->advisor)
            ->getJson('/api/v1/appointments?status=pending')
            ->assertStatus(200)
            ->assertJsonCount(2, 'data');
    }

    public function test_technician_sees_only_own_assigned_pending(): void
    {
        $otherTech = Technician::create([
            'uuid' => (string) Str::uuid(), 'dealership_id' => $this->dealership->id,
            'first_name' => 'Bob', 'last_name' => 'Other', 'status' => 'active',
        ]);
        $otherTech->specializations()->attach($this->serviceType->id);

        $otherBay = ServiceBay::create([
            'uuid' => (string) Str::uuid(), 'dealership_id' => $this->dealership->id,
            'name' => 'Bay 2', 'bay_type' => 'general', 'status' => 'active',
        ]);

        $otherCustomer = Customer::factory()->create();
        $otherVehicle = Vehicle::factory()->for($otherCustomer)->create();
        $otherUser = User::factory()->create(['role' => 'customer']);
        $otherCustomer->update(['user_id' => $otherUser->id]);

        // Book with $this->technician
        $this->bookAt(9);

        // Book with otherTech
        $this->actingAs($otherUser)
            ->postJson('/api/v1/appointments', [
                'customer_uuid' => $otherCustomer->uuid,
                'vehicle_uuid' => $otherVehicle->uuid,
                'service_type_uuid' => $this->serviceType->uuid,
                'technician_uuid' => $otherTech->uuid,
                'service_bay_uuid' => $otherBay->uuid,
                'scheduled_start_at' => now()->addDay()->setTime(10, 0)->toIso8601String(),
            ]);

        $this->actingAs($this->techUser)
            ->getJson('/api/v1/appointments?status=pending')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');
    }

    public function test_technician_does_not_see_other_technicians_pending(): void
    {
        $otherTechUser = User::factory()->create(['role' => 'technician']);
        $otherTech = Technician::create([
            'uuid' => (string) Str::uuid(), 'dealership_id' => $this->dealership->id,
            'first_name' => 'Bob', 'last_name' => 'Other', 'status' => 'active',
        ]);
        $otherTechUser->technician()->save($otherTech);

        $this->bookAt(9); // assigned to $this->technician

        $this->actingAs($otherTechUser)
            ->getJson('/api/v1/appointments?status=pending')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');
    }

    public function test_customer_can_filter_own_pending_appointments(): void
    {
        $this->bookAt(9);
        
        // Confirm one appointment
        $this->actingAs($this->advisor)
            ->patchJson('/api/v1/appointments/'.Appointment::first()->uuid.'/confirm');
        
        $this->bookAt(11);

        $this->actingAs($this->customerUser)
            ->getJson('/api/v1/appointments?status=pending')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');
    }

    public function test_only_pending_status_returned(): void
    {
        $this->bookAt(9);

        // Confirm one to make it non-pending
        $this->actingAs($this->advisor)
            ->patchJson('/api/v1/appointments/'.Appointment::first()->uuid.'/confirm');

        $this->actingAs($this->advisor)
            ->getJson('/api/v1/appointments?status=pending')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');
    }

    public function test_results_ordered_by_scheduled_start_at_desc(): void
    {
        $this->bookAt(11);
        $this->bookAt(9);
        $this->bookAt(10);

        $response = $this->actingAs($this->advisor)
            ->getJson('/api/v1/appointments?status=pending')
            ->assertStatus(200)
            ->assertJsonCount(3, 'data');

        $times = collect($response->json('data'))->pluck('scheduled_start_at');
        $this->assertEquals($times->sortDesc()->values()->all(), $times->values()->all());
    }

    public function test_pagination_returns_cursor_when_results_exceed_per_page(): void
    {
        $this->bookAt(9);
        $this->bookAt(10);
        $this->bookAt(11);

        $response = $this->actingAs($this->advisor)
            ->getJson('/api/v1/appointments?status=pending&per_page=2')
            ->assertStatus(200)
            ->assertJsonCount(2, 'data');

        $this->assertNotNull($response->json('meta.next_cursor'));
    }

    public function test_no_pending_appointments_returns_empty(): void
    {
        $this->actingAs($this->advisor)
            ->getJson('/api/v1/appointments?status=pending')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.next_cursor', null);
    }
}
