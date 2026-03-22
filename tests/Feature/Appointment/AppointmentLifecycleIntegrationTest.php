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

class AppointmentLifecycleIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private Dealership $dealership;

    private ServiceType $serviceType;

    private Technician $technician;

    private Technician $technician2;

    private ServiceBay $bay;

    private ServiceBay $bay2;

    private Customer $customer;

    private Vehicle $vehicle;

    private User $customerUser;

    private User $advisor;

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

        $this->technician2 = Technician::create([
            'uuid' => (string) Str::uuid(),
            'dealership_id' => $this->dealership->id,
            'first_name' => 'John',
            'last_name' => 'Mechanic',
            'email' => 'john@test.com',
            'status' => 'active',
        ]);
        $this->technician2->specializations()->attach($this->serviceType->id);

        $this->bay = ServiceBay::create([
            'uuid' => (string) Str::uuid(),
            'dealership_id' => $this->dealership->id,
            'name' => 'Bay 1',
            'bay_type' => 'general',
            'status' => 'active',
        ]);

        $this->bay2 = ServiceBay::create([
            'uuid' => (string) Str::uuid(),
            'dealership_id' => $this->dealership->id,
            'name' => 'Bay 2',
            'bay_type' => 'general',
            'status' => 'active',
        ]);

        $this->customerUser = User::factory()->create(['role' => 'customer']);
        $this->customer = Customer::factory()->create(['user_id' => $this->customerUser->id]);
        $this->vehicle = Vehicle::factory()->for($this->customer)->create();

        $this->advisor = User::factory()->serviceAdvisor()->create();
    }

    public function test_full_lifecycle_book_confirm_reschedule_cancel(): void
    {
        // Step 1: Book an appointment (POST /api/v1/appointments)
        $scheduledStart = now()->addDays(2)->setTime(10, 0);

        $bookResponse = $this->actingAs($this->customerUser)
            ->postJson('/api/v1/appointments', [
                'customer_uuid' => $this->customer->uuid,
                'vehicle_uuid' => $this->vehicle->uuid,
                'service_type_uuid' => $this->serviceType->uuid,
                'technician_uuid' => $this->technician->uuid,
                'service_bay_uuid' => $this->bay->uuid,
                'scheduled_start_at' => $scheduledStart->toIso8601String(),
            ]);

        $bookResponse->assertStatus(201)
            ->assertJsonStructure([
                'data' => [
                    'uuid',
                    'status',
                    'scheduled_start_at',
                    'scheduled_end_at',
                    'customer',
                    'vehicle',
                    'service_type',
                    'technician',
                    'service_bay',
                ],
            ])
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.scheduled_start_at', $scheduledStart->toIso8601String())
            ->assertJsonPath('data.customer.uuid', $this->customer->uuid)
            ->assertJsonPath('data.vehicle.uuid', $this->vehicle->uuid)
            ->assertJsonPath('data.technician.uuid', $this->technician->uuid)
            ->assertJsonPath('data.service_bay.uuid', $this->bay->uuid);

        $appointmentUuid = $bookResponse->json('data.uuid');
        $this->assertNotNull($appointmentUuid);

        // Verify appointment exists in database with pending status
        $this->assertDatabaseHas('appointments', [
            'uuid' => $appointmentUuid,
            'status' => 'pending',
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'technician_id' => $this->technician->id,
            'service_bay_id' => $this->bay->id,
        ]);

        // Step 2: Confirm the appointment (PATCH /api/v1/appointments/{uuid}/confirm)
        $confirmResponse = $this->actingAs($this->advisor)
            ->patchJson("/api/v1/appointments/{$appointmentUuid}/confirm");

        $confirmResponse->assertStatus(200)
            ->assertJsonPath('data.uuid', $appointmentUuid)
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.scheduled_start_at', $scheduledStart->toIso8601String());

        // Verify status changed to confirmed
        $this->assertDatabaseHas('appointments', [
            'uuid' => $appointmentUuid,
            'status' => 'confirmed',
        ]);

        // Step 3: Reschedule the appointment (PATCH /api/v1/appointments/{uuid}/reschedule)
        $newScheduledStart = now()->addDays(3)->setTime(14, 0);
        $expectedEndTime = $newScheduledStart->copy()->addMinutes($this->serviceType->estimated_duration_minutes);

        $rescheduleResponse = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointmentUuid}/reschedule", [
                'technician_uuid' => $this->technician2->uuid,
                'service_bay_uuid' => $this->bay2->uuid,
                'scheduled_start_at' => $newScheduledStart->toIso8601String(),
            ]);

        $rescheduleResponse->assertStatus(200)
            ->assertJsonPath('data.uuid', $appointmentUuid)
            ->assertJsonPath('data.status', 'confirmed') // Status remains confirmed after reschedule
            ->assertJsonPath('data.scheduled_start_at', $newScheduledStart->toIso8601String())
            ->assertJsonPath('data.scheduled_end_at', $expectedEndTime->toIso8601String())
            ->assertJsonPath('data.technician.uuid', $this->technician2->uuid)
            ->assertJsonPath('data.service_bay.uuid', $this->bay2->uuid);

        // Verify appointment was rescheduled with new time and resources
        $this->assertDatabaseHas('appointments', [
            'uuid' => $appointmentUuid,
            'status' => 'confirmed',
            'technician_id' => $this->technician2->id,
            'service_bay_id' => $this->bay2->id,
            'scheduled_start_at' => $newScheduledStart,
            'scheduled_end_at' => $expectedEndTime,
        ]);

        // Step 4: Cancel the appointment (PATCH /api/v1/appointments/{uuid}/cancel)
        $cancellationReason = 'Customer requested cancellation after rescheduling';

        $cancelResponse = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointmentUuid}/cancel", [
                'reason' => $cancellationReason,
            ]);

        $cancelResponse->assertStatus(200)
            ->assertJsonPath('data.uuid', $appointmentUuid)
            ->assertJsonPath('data.status', 'cancelled');

        // Verify appointment is now cancelled
        $this->assertDatabaseHas('appointments', [
            'uuid' => $appointmentUuid,
            'status' => 'cancelled',
        ]);

        // Verify cancellation reason was appended to notes (use withTrashed since appointment is soft-deleted)
        $appointment = Appointment::withTrashed()->where('uuid', $appointmentUuid)->first();
        $this->assertStringContainsString("Cancellation reason: {$cancellationReason}", $appointment->notes);

        // Final verification: cancelled appointment is soft-deleted and returns 404 on GET
        $this->actingAs($this->customerUser)
            ->getJson("/api/v1/appointments/{$appointmentUuid}")
            ->assertStatus(404);
    }
}
