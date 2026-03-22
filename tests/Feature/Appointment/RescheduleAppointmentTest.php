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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

class RescheduleAppointmentTest extends TestCase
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

        $this->customer = Customer::factory()->create();
        $this->vehicle = Vehicle::factory()->for($this->customer)->create();
        $this->customerUser = User::factory()->create([
            'uuid' => $this->customer->uuid,
            'role' => 'customer',
        ]);
        $this->customerUser->customer()->save($this->customer);

        $this->advisor = User::factory()->serviceAdvisor()->create();
    }

    private function bookAppointment(string $status = 'pending', ?string $startTime = null): Appointment
    {
        $scheduledStart = $startTime 
            ? now()->parse($startTime) 
            : now()->addDay()->setTime(9, 0);

        $response = $this->actingAs($this->customerUser)
            ->postJson('/api/v1/appointments', [
                'customer_uuid' => $this->customer->uuid,
                'vehicle_uuid' => $this->vehicle->uuid,
                'service_type_uuid' => $this->serviceType->uuid,
                'technician_uuid' => $this->technician->uuid,
                'service_bay_uuid' => $this->bay->uuid,
                'scheduled_start_at' => $scheduledStart->toIso8601String(),
            ]);

        $appointment = Appointment::where('uuid', $response->json('data.uuid'))->first();

        if ($status !== 'pending') {
            $appointment->update(['status' => $status]);
        }

        return $appointment->fresh();
    }

    public function test_valid_reschedule_returns_200_with_new_scheduled_start_at(): void
    {
        $appointment = $this->bookAppointment('confirmed');
        $newStartTime = now()->addDays(2)->setTime(14, 0);

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/reschedule", [
                'technician_uuid' => $this->technician2->uuid,
                'service_bay_uuid' => $this->bay2->uuid,
                'scheduled_start_at' => $newStartTime->toIso8601String(),
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.uuid', $appointment->uuid)
            ->assertJsonPath('data.scheduled_start_at', $newStartTime->toIso8601String())
            ->assertJsonPath('data.technician.uuid', $this->technician2->uuid)
            ->assertJsonPath('data.service_bay.uuid', $this->bay2->uuid);
    }

    public function test_scheduled_end_at_recomputed_server_side(): void
    {
        $appointment = $this->bookAppointment('confirmed');
        $newStartTime = now()->addDays(2)->setTime(10, 0);
        $expectedEndTime = $newStartTime->copy()->addMinutes($this->serviceType->estimated_duration_minutes);

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/reschedule", [
                'technician_uuid' => $this->technician2->uuid,
                'service_bay_uuid' => $this->bay2->uuid,
                'scheduled_start_at' => $newStartTime->toIso8601String(),
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.scheduled_end_at', $expectedEndTime->toIso8601String());

        $this->assertDatabaseHas('appointments', [
            'uuid' => $appointment->uuid,
            'scheduled_start_at' => $newStartTime,
            'scheduled_end_at' => $expectedEndTime,
        ]);
    }

    public function test_reschedule_to_conflicting_bay_slot_returns_409(): void
    {
        // Book first appointment
        $firstAppointment = $this->bookAppointment('confirmed', now()->addDays(2)->setTime(10, 0)->toIso8601String());
        
        // Book second appointment at different time
        $secondAppointment = $this->bookAppointment('confirmed', now()->addDays(3)->setTime(14, 0)->toIso8601String());
        
        $originalStartTime = $secondAppointment->scheduled_start_at;
        $originalBayId = $secondAppointment->service_bay_id;
        $originalTechnicianId = $secondAppointment->technician_id;

        // Try to reschedule second appointment to conflict with first (same bay)
        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$secondAppointment->uuid}/reschedule", [
                'technician_uuid' => $this->technician2->uuid,
                'service_bay_uuid' => $this->bay->uuid, // Same bay as first appointment
                'scheduled_start_at' => $firstAppointment->scheduled_start_at->toIso8601String(),
            ]);

        $response->assertStatus(409)
            ->assertJsonStructure([
                'type',
                'title',
                'status',
                'detail',
            ])
            ->assertJsonPath('type', 'https://api.keyloop.com/errors/slot-unavailable')
            ->assertJsonPath('title', 'Slot Unavailable')
            ->assertJsonPath('status', 409);

        // Verify the original appointment remains unchanged
        $this->assertDatabaseHas('appointments', [
            'uuid' => $secondAppointment->uuid,
            'scheduled_start_at' => $originalStartTime,
            'service_bay_id' => $originalBayId,
            'technician_id' => $originalTechnicianId,
            'status' => 'confirmed',
        ]);
    }

    public function test_reschedule_to_conflicting_technician_slot_returns_409(): void
    {
        // Book first appointment
        $firstAppointment = $this->bookAppointment('confirmed', now()->addDays(2)->setTime(10, 0)->toIso8601String());
        
        // Book second appointment at different time
        $secondAppointment = $this->bookAppointment('confirmed', now()->addDays(3)->setTime(14, 0)->toIso8601String());
        
        $originalStartTime = $secondAppointment->scheduled_start_at;
        $originalBayId = $secondAppointment->service_bay_id;
        $originalTechnicianId = $secondAppointment->technician_id;

        // Try to reschedule second appointment to conflict with first (same technician)
        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$secondAppointment->uuid}/reschedule", [
                'technician_uuid' => $this->technician->uuid, // Same technician as first appointment
                'service_bay_uuid' => $this->bay2->uuid,
                'scheduled_start_at' => $firstAppointment->scheduled_start_at->toIso8601String(),
            ]);

        $response->assertStatus(409)
            ->assertJsonStructure([
                'type',
                'title',
                'status',
                'detail',
            ])
            ->assertJsonPath('type', 'https://api.keyloop.com/errors/slot-unavailable')
            ->assertJsonPath('title', 'Slot Unavailable')
            ->assertJsonPath('status', 409);

        // Verify the original appointment remains unchanged
        $this->assertDatabaseHas('appointments', [
            'uuid' => $secondAppointment->uuid,
            'scheduled_start_at' => $originalStartTime,
            'service_bay_id' => $originalBayId,
            'technician_id' => $originalTechnicianId,
            'status' => 'confirmed',
        ]);
    }

    public function test_new_technician_not_qualified_for_service_type_returns_422(): void
    {
        $appointment = $this->bookAppointment('confirmed');
        
        // Create unqualified technician (no specializations for the service type)
        $unqualifiedTech = Technician::create([
            'uuid' => (string) Str::uuid(),
            'dealership_id' => $this->dealership->id,
            'first_name' => 'Unqualified',
            'last_name' => 'Tech',
            'email' => 'unqualified@test.com',
            'status' => 'active',
        ]);
        // Explicitly do NOT attach any specializations to this technician

        $newStartTime = now()->addDays(2)->setTime(14, 0);

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/reschedule", [
                'technician_uuid' => $unqualifiedTech->uuid,
                'service_bay_uuid' => $this->bay2->uuid,
                'scheduled_start_at' => $newStartTime->toIso8601String(),
            ]);

        // Should return 422 or 409 when technician is not qualified for the service type
        $this->assertContains($response->status(), [422, 409], 
            'Expected 422 or 409 when rescheduling to unqualified technician');
        
        $response->assertJsonStructure([
            'type',
            'title',
            'status',
            'detail',
        ]);

        // Verify error message mentions technician qualification
        $detail = $response->json('detail');
        $this->assertNotNull($detail);
        $this->assertStringContainsStringIgnoringCase('qualified', $detail);
        
        // Verify the appointment was NOT modified
        $appointment->refresh();
        $this->assertNotEquals($unqualifiedTech->id, $appointment->technician_id, 
            'Appointment should not be rescheduled to unqualified technician');
    }

    public function test_old_slot_is_freed_after_reschedule(): void
    {
        $originalStartTime = now()->addDays(2)->setTime(10, 0);
        $appointment = $this->bookAppointment('confirmed', $originalStartTime->toIso8601String());
        
        $scheduledDate = $appointment->scheduled_start_at->toDateString();
        $originalStart = $appointment->scheduled_start_at->toIso8601String();

        // Query availability before reschedule - check resource counts for the original slot
        $beforeResponse = $this->actingAs($this->customerUser)
            ->getJson("/api/v1/availability/slots?dealership_uuid={$this->dealership->uuid}&service_type_uuid={$this->serviceType->uuid}&date={$scheduledDate}");

        $beforeResponse->assertStatus(200);
        $beforeSlots = $beforeResponse->json('data');
        
        $slotBefore = collect($beforeSlots)->firstWhere('slot_start', $originalStart);
        $techCountBefore = $slotBefore['available_technicians_count'] ?? 0;
        $bayCountBefore = $slotBefore['available_bays_count'] ?? 0;

        // Reschedule to a different date/time
        $newStartTime = now()->addDays(3)->setTime(14, 0);
        $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/reschedule", [
                'technician_uuid' => $this->technician2->uuid,
                'service_bay_uuid' => $this->bay2->uuid,
                'scheduled_start_at' => $newStartTime->toIso8601String(),
            ])
            ->assertStatus(200);

        // Query availability after reschedule - original slot should have increased availability
        $afterResponse = $this->actingAs($this->customerUser)
            ->getJson("/api/v1/availability/slots?dealership_uuid={$this->dealership->uuid}&service_type_uuid={$this->serviceType->uuid}&date={$scheduledDate}");

        $afterResponse->assertStatus(200);
        $afterSlots = $afterResponse->json('data');
        
        $slotAfter = collect($afterSlots)->firstWhere('slot_start', $originalStart);
        
        // The slot should now exist (if it didn't before due to no availability)
        $this->assertNotNull($slotAfter, 'Original slot should be available after rescheduling');
        
        $techCountAfter = $slotAfter['available_technicians_count'];
        $bayCountAfter = $slotAfter['available_bays_count'];

        // At least one resource count should have increased (the freed technician or bay)
        $this->assertTrue(
            $techCountAfter > $techCountBefore || $bayCountAfter > $bayCountBefore,
            "Expected resource availability to increase after reschedule. Before: {$techCountBefore} techs, {$bayCountBefore} bays. After: {$techCountAfter} techs, {$bayCountAfter} bays."
        );
    }

    public function test_reschedule_cancelled_appointment_returns_422(): void
    {
        $appointment = $this->bookAppointment('cancelled');
        $newStartTime = now()->addDays(2)->setTime(14, 0);

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/reschedule", [
                'technician_uuid' => $this->technician2->uuid,
                'service_bay_uuid' => $this->bay2->uuid,
                'scheduled_start_at' => $newStartTime->toIso8601String(),
            ]);

        $response->assertStatus(422)
            ->assertJsonStructure([
                'type',
                'title',
                'status',
                'detail',
            ])
            ->assertJsonPath('type', 'https://api.keyloop.com/errors/invalid-state')
            ->assertJsonPath('title', 'Invalid State Transition')
            ->assertJsonPath('status', 422)
            ->assertJsonFragment(['detail' => 'Cannot reschedule a terminal appointment.']);
    }

    public function test_reschedule_completed_appointment_returns_422(): void
    {
        $appointment = $this->bookAppointment('completed');
        $newStartTime = now()->addDays(2)->setTime(14, 0);

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/reschedule", [
                'technician_uuid' => $this->technician2->uuid,
                'service_bay_uuid' => $this->bay2->uuid,
                'scheduled_start_at' => $newStartTime->toIso8601String(),
            ]);

        $response->assertStatus(422)
            ->assertJsonStructure([
                'type',
                'title',
                'status',
                'detail',
            ])
            ->assertJsonPath('type', 'https://api.keyloop.com/errors/invalid-state')
            ->assertJsonPath('title', 'Invalid State Transition')
            ->assertJsonPath('status', 422)
            ->assertJsonFragment(['detail' => 'Cannot reschedule a terminal appointment.']);
    }

    public function test_customer_reschedules_another_customers_appointment_returns_403(): void
    {
        $appointment = $this->bookAppointment('confirmed');

        $otherCustomer = Customer::factory()->create();
        $otherUser = User::factory()->create(['role' => 'customer']);
        $otherUser->customer()->save($otherCustomer);

        $newStartTime = now()->addDays(2)->setTime(14, 0);

        $response = $this->actingAs($otherUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/reschedule", [
                'technician_uuid' => $this->technician2->uuid,
                'service_bay_uuid' => $this->bay2->uuid,
                'scheduled_start_at' => $newStartTime->toIso8601String(),
            ]);

        $response->assertStatus(403);

        // Verify appointment was not modified
        $this->assertDatabaseHas('appointments', [
            'uuid' => $appointment->uuid,
            'scheduled_start_at' => $appointment->scheduled_start_at,
        ]);
    }

    public function test_service_advisor_can_reschedule_any_appointment(): void
    {
        $appointment = $this->bookAppointment('confirmed');
        $newStartTime = now()->addDays(2)->setTime(14, 0);

        $response = $this->actingAs($this->advisor)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/reschedule", [
                'technician_uuid' => $this->technician2->uuid,
                'service_bay_uuid' => $this->bay2->uuid,
                'scheduled_start_at' => $newStartTime->toIso8601String(),
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.uuid', $appointment->uuid)
            ->assertJsonPath('data.scheduled_start_at', $newStartTime->toIso8601String());
    }

    public function test_status_remains_confirmed_after_reschedule(): void
    {
        $appointment = $this->bookAppointment('confirmed');
        $newStartTime = now()->addDays(2)->setTime(14, 0);

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/reschedule", [
                'technician_uuid' => $this->technician2->uuid,
                'service_bay_uuid' => $this->bay2->uuid,
                'scheduled_start_at' => $newStartTime->toIso8601String(),
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.status', 'confirmed');

        $this->assertDatabaseHas('appointments', [
            'uuid' => $appointment->uuid,
            'status' => 'confirmed',
        ]);
    }

    public function test_cache_invalidated_after_reschedule(): void
    {
        $appointment = $this->bookAppointment('confirmed');
        $cacheKey = "test:dealership:{$this->dealership->uuid}";

        Cache::tags(["dealership:{$this->dealership->uuid}"])->put($cacheKey, 'test-value', 3600);

        $this->assertEquals('test-value', Cache::tags(["dealership:{$this->dealership->uuid}"])->get($cacheKey));

        $newStartTime = now()->addDays(2)->setTime(14, 0);
        $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/reschedule", [
                'technician_uuid' => $this->technician2->uuid,
                'service_bay_uuid' => $this->bay2->uuid,
                'scheduled_start_at' => $newStartTime->toIso8601String(),
            ])
            ->assertStatus(200);

        $this->assertNull(Cache::tags(["dealership:{$this->dealership->uuid}"])->get($cacheKey));
    }

    public function test_concurrent_reschedule_race_condition_only_first_succeeds(): void
    {
        // Book two appointments at different times
        $appointment1 = $this->bookAppointment('confirmed', now()->addDays(2)->setTime(9, 0)->toIso8601String());
        $appointment2 = $this->bookAppointment('confirmed', now()->addDays(3)->setTime(9, 0)->toIso8601String());

        $targetTime = now()->addDays(4)->setTime(10, 0);

        // First reschedule should succeed
        $response1 = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment1->uuid}/reschedule", [
                'technician_uuid' => $this->technician->uuid,
                'service_bay_uuid' => $this->bay->uuid,
                'scheduled_start_at' => $targetTime->toIso8601String(),
            ]);

        $response1->assertStatus(200);

        // Second reschedule to same slot should fail (conflict)
        $response2 = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment2->uuid}/reschedule", [
                'technician_uuid' => $this->technician->uuid,
                'service_bay_uuid' => $this->bay->uuid,
                'scheduled_start_at' => $targetTime->toIso8601String(),
            ]);

        $response2->assertStatus(409)
            ->assertJsonPath('type', 'https://api.keyloop.com/errors/slot-unavailable');
    }

    public function test_missing_required_fields_in_reschedule_request_returns_422(): void
    {
        $appointment = $this->bookAppointment('confirmed');

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/reschedule", []);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['technician_uuid', 'service_bay_uuid', 'scheduled_start_at']);
    }

    public function test_missing_technician_uuid_returns_422(): void
    {
        $appointment = $this->bookAppointment('confirmed');
        $newStartTime = now()->addDays(2)->setTime(14, 0);

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/reschedule", [
                'service_bay_uuid' => $this->bay2->uuid,
                'scheduled_start_at' => $newStartTime->toIso8601String(),
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['technician_uuid'])
            ->assertJsonStructure([
                'type',
                'title',
                'status',
                'detail',
                'errors' => [
                    'technician_uuid',
                ],
            ]);
    }

    public function test_missing_service_bay_uuid_returns_422(): void
    {
        $appointment = $this->bookAppointment('confirmed');
        $newStartTime = now()->addDays(2)->setTime(14, 0);

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/reschedule", [
                'technician_uuid' => $this->technician2->uuid,
                'scheduled_start_at' => $newStartTime->toIso8601String(),
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['service_bay_uuid'])
            ->assertJsonStructure([
                'type',
                'title',
                'status',
                'detail',
                'errors' => [
                    'service_bay_uuid',
                ],
            ]);
    }

    public function test_missing_scheduled_start_at_returns_422(): void
    {
        $appointment = $this->bookAppointment('confirmed');

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/reschedule", [
                'technician_uuid' => $this->technician2->uuid,
                'service_bay_uuid' => $this->bay2->uuid,
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['scheduled_start_at'])
            ->assertJsonStructure([
                'type',
                'title',
                'status',
                'detail',
                'errors' => [
                    'scheduled_start_at',
                ],
            ]);
    }

    public function test_invalid_uuid_format_returns_404(): void
    {
        $invalidUuids = [
            'invalid-uuid',
            '123',
            'not-a-uuid',
            'abc-def-ghi',
            '12345678-1234-1234-1234-12345678901', // Too short
            'xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx', // Invalid characters
        ];

        $newStartTime = now()->addDays(2)->setTime(14, 0);

        foreach ($invalidUuids as $invalidUuid) {
            $response = $this->actingAs($this->customerUser)
                ->patchJson("/api/v1/appointments/{$invalidUuid}/reschedule", [
                    'technician_uuid' => $this->technician2->uuid,
                    'service_bay_uuid' => $this->bay2->uuid,
                    'scheduled_start_at' => $newStartTime->toIso8601String(),
                ]);

            $response->assertStatus(404)
                ->assertJsonStructure([
                    'type',
                    'title',
                    'status',
                    'detail',
                ]);
        }
    }

    public function test_reschedule_with_start_at_in_the_past_returns_422(): void
    {
        $appointment = $this->bookAppointment('confirmed');
        $pastTime = now()->subDay();

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/reschedule", [
                'technician_uuid' => $this->technician2->uuid,
                'service_bay_uuid' => $this->bay2->uuid,
                'scheduled_start_at' => $pastTime->toIso8601String(),
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['scheduled_start_at'])
            ->assertJsonStructure([
                'type',
                'title',
                'status',
                'detail',
                'errors' => [
                    'scheduled_start_at',
                ],
            ]);
    }

    public function test_reschedule_with_invalid_technician_uuid_returns_404(): void
    {
        $appointment = $this->bookAppointment('confirmed');
        $fakeUuid = (string) Str::uuid();
        $newStartTime = now()->addDays(2)->setTime(14, 0);

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/reschedule", [
                'technician_uuid' => $fakeUuid,
                'service_bay_uuid' => $this->bay2->uuid,
                'scheduled_start_at' => $newStartTime->toIso8601String(),
            ]);

        $response->assertStatus(404)
            ->assertJsonStructure([
                'type',
                'title',
                'status',
                'detail',
            ])
            ->assertJsonPath('status', 404);
    }

    public function test_reschedule_with_invalid_service_bay_uuid_returns_404(): void
    {
        $appointment = $this->bookAppointment('confirmed');
        $fakeUuid = (string) Str::uuid();
        $newStartTime = now()->addDays(2)->setTime(14, 0);

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/reschedule", [
                'technician_uuid' => $this->technician2->uuid,
                'service_bay_uuid' => $fakeUuid,
                'scheduled_start_at' => $newStartTime->toIso8601String(),
            ]);

        $response->assertStatus(404)
            ->assertJsonStructure([
                'type',
                'title',
                'status',
                'detail',
            ])
            ->assertJsonPath('status', 404);
    }
}
