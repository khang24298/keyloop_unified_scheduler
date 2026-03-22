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

class ConfirmAppointmentTest extends TestCase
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

    private function bookPendingAppointment(): Appointment
    {
        $response = $this->actingAs($this->customerUser)
            ->postJson('/api/v1/appointments', [
                'customer_uuid'      => $this->customer->uuid,
                'vehicle_uuid'       => $this->vehicle->uuid,
                'service_type_uuid'  => $this->serviceType->uuid,
                'technician_uuid'    => $this->technician->uuid,
                'service_bay_uuid'   => $this->bay->uuid,
                'scheduled_start_at' => now()->addDay()->setTime(9, 0)->toIso8601String(),
            ]);

        return Appointment::where('uuid', $response->json('data.uuid'))->first();
    }

    public function test_service_advisor_confirms_any_pending_appointment(): void
    {
        $appointment = $this->bookPendingAppointment();

        $this->actingAs($this->advisor)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/confirm")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'confirmed');
    }

    public function test_technician_confirms_own_assigned_pending_appointment(): void
    {
        $appointment = $this->bookPendingAppointment();

        $this->actingAs($this->techUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/confirm")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'confirmed');
    }

    public function test_technician_cannot_confirm_another_technicians_appointment(): void
    {
        $otherTech = Technician::create([
            'uuid' => (string) Str::uuid(), 'dealership_id' => $this->dealership->id,
            'first_name' => 'Bob', 'last_name' => 'Other',
            'status' => 'active',
        ]);
        $otherTechUser = User::factory()->create(['role' => 'technician']);
        $otherTechUser->technician()->save($otherTech);

        $appointment = $this->bookPendingAppointment(); // assigned to $this->technician

        $this->actingAs($otherTechUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/confirm")
            ->assertStatus(403);
    }

    public function test_customer_cannot_confirm_appointment(): void
    {
        $appointment = $this->bookPendingAppointment();

        $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/confirm")
            ->assertStatus(403);
    }

    public function test_confirm_already_confirmed_appointment_returns_422(): void
    {
        $appointment = $this->bookPendingAppointment();
        $appointment->update(['status' => 'confirmed']);

        $this->actingAs($this->advisor)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/confirm")
            ->assertStatus(422);
    }

    public function test_confirm_cancelled_appointment_returns_422(): void
    {
        $appointment = $this->bookPendingAppointment();
        $appointment->update(['status' => 'cancelled']);

        $this->actingAs($this->advisor)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/confirm")
            ->assertStatus(422);
    }

    public function test_confirm_completed_appointment_returns_422(): void
    {
        $appointment = $this->bookPendingAppointment();
        $appointment->update(['status' => 'completed']);

        $this->actingAs($this->advisor)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/confirm")
            ->assertStatus(422);
    }

    public function test_nonexistent_appointment_returns_404(): void
    {
        $this->actingAs($this->advisor)
            ->patchJson('/api/v1/appointments/' . (string) Str::uuid() . '/confirm')
            ->assertStatus(404);
    }
}
