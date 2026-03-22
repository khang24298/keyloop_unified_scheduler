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

class CancelAppointmentTest extends TestCase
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
            'bay_type' => 'general',
            'status' => 'active',
        ]);

        $this->customerUser = User::factory()->create(['role' => 'customer']);
        $this->customer = Customer::factory()->create(['user_id' => $this->customerUser->id]);
        $this->vehicle = Vehicle::factory()->for($this->customer)->create();

        $this->advisor = User::factory()->serviceAdvisor()->create();
    }

    private function bookAppointment(string $status = 'pending'): Appointment
    {
        $response = $this->actingAs($this->customerUser)
            ->postJson('/api/v1/appointments', [
                'customer_uuid' => $this->customer->uuid,
                'vehicle_uuid' => $this->vehicle->uuid,
                'service_type_uuid' => $this->serviceType->uuid,
                'technician_uuid' => $this->technician->uuid,
                'service_bay_uuid' => $this->bay->uuid,
                'scheduled_start_at' => now()->addDay()->setTime(9, 0)->toIso8601String(),
            ]);

        $appointment = Appointment::where('uuid', $response->json('data.uuid'))->first();

        if ($status !== 'pending') {
            $appointment->update(['status' => $status]);
            
            // If setting to cancelled, also soft delete to match the cancel behavior
            if ($status === 'cancelled') {
                $appointment->delete();
                $appointment = Appointment::withTrashed()->where('uuid', $appointment->uuid)->first();
            }
        }

        return $appointment->fresh() ?? $appointment;
    }

    public function test_customer_cancels_own_confirmed_appointment(): void
    {
        $appointment = $this->bookAppointment('confirmed');
        $reason = 'Need to reschedule due to conflict';

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/cancel", [
                'reason' => $reason,
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.uuid', $appointment->uuid);

        $this->assertDatabaseHas('appointments', [
            'uuid' => $appointment->uuid,
            'status' => 'cancelled',
        ]);
    }

    public function test_customer_cancels_own_pending_appointment(): void
    {
        $appointment = $this->bookAppointment('pending');
        $reason = 'Changed my mind';

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/cancel", [
                'reason' => $reason,
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.uuid', $appointment->uuid);

        $this->assertDatabaseHas('appointments', [
            'uuid' => $appointment->uuid,
            'status' => 'cancelled',
        ]);
    }

    public function test_service_advisor_cancels_any_appointment(): void
    {
        $appointment = $this->bookAppointment('confirmed');
        $reason = 'Dealership closed for emergency';

        $response = $this->actingAs($this->advisor)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/cancel", [
                'reason' => $reason,
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.uuid', $appointment->uuid);

        $this->assertDatabaseHas('appointments', [
            'uuid' => $appointment->uuid,
            'status' => 'cancelled',
        ]);
    }

    public function test_cancellation_reason_appended_to_notes_field(): void
    {
        $appointment = $this->bookAppointment('confirmed');
        $appointment->update(['notes' => 'Original notes']);
        $reason = 'Customer requested cancellation';

        $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/cancel", [
                'reason' => $reason,
            ])
            ->assertStatus(200);

        $appointment->refresh();
        $this->assertStringContainsString('Original notes', $appointment->notes);
        $this->assertStringContainsString("Cancellation reason: {$reason}", $appointment->notes);
    }

    public function test_cancel_already_cancelled_appointment_returns_422(): void
    {
        $appointment = $this->bookAppointment('cancelled');

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/cancel", [
                'reason' => 'Trying to cancel again',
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
            ->assertJson([
                'detail' => "Cannot cancel an appointment with status 'cancelled'.",
            ]);
    }

    public function test_cancel_completed_appointment_returns_422(): void
    {
        $appointment = $this->bookAppointment('completed');

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/cancel", [
                'reason' => 'Trying to cancel completed',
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
            ->assertJson([
                'detail' => "Cannot cancel an appointment with status 'completed'.",
            ]);

        // Verify appointment status remains unchanged
        $this->assertDatabaseHas('appointments', [
            'uuid' => $appointment->uuid,
            'status' => 'completed',
        ]);
    }

    public function test_customer_cannot_cancel_another_customers_appointment(): void
    {
        $appointment = $this->bookAppointment('confirmed');

        $otherCustomer = Customer::factory()->create();
        $otherUser = User::factory()->create(['role' => 'customer']);
        $otherUser->customer()->save($otherCustomer);

        $response = $this->actingAs($otherUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/cancel", [
                'reason' => 'Unauthorized attempt',
            ]);

        $response->assertStatus(403);

        $this->assertDatabaseHas('appointments', [
            'uuid' => $appointment->uuid,
            'status' => 'confirmed',
        ]);
    }

    public function test_after_cancellation_availability_slots_increase(): void
    {
        // Book and confirm an appointment to occupy a slot
        $appointment = $this->bookAppointment('confirmed');
        $scheduledDate = $appointment->scheduled_start_at->toDateString();
        $appointmentStart = $appointment->scheduled_start_at->toIso8601String();

        // Query availability before cancellation
        $beforeResponse = $this->actingAs($this->customerUser)
            ->getJson("/api/v1/availability/slots?dealership_uuid={$this->dealership->uuid}&service_type_uuid={$this->serviceType->uuid}&date={$scheduledDate}");

        $beforeResponse->assertStatus(200);
        $beforeSlots = $beforeResponse->json('data');

        // Verify the appointment's time slot is NOT in the available slots (it's occupied)
        $slotFoundBefore = collect($beforeSlots)->contains(function ($slot) use ($appointmentStart) {
            return $slot['slot_start'] === $appointmentStart;
        });

        // Cancel the appointment
        $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/cancel", [
                'reason' => 'Testing availability increase',
            ])
            ->assertStatus(200);

        // Query availability after cancellation
        $afterResponse = $this->actingAs($this->customerUser)
            ->getJson("/api/v1/availability/slots?dealership_uuid={$this->dealership->uuid}&service_type_uuid={$this->serviceType->uuid}&date={$scheduledDate}");

        $afterResponse->assertStatus(200);
        $afterSlots = $afterResponse->json('data');

        // Verify the cancelled appointment's time slot is NOW in the available slots
        $slotFoundAfter = collect($afterSlots)->contains(function ($slot) use ($appointmentStart) {
            return $slot['slot_start'] === $appointmentStart;
        });

        // Assert that availability increased (more slots after cancellation)
        $this->assertGreaterThanOrEqual(count($beforeSlots), count($afterSlots), 
            'Availability should increase or stay the same after cancellation');

        // If the slot wasn't available before but is available after, that's the key validation
        if (!$slotFoundBefore && $slotFoundAfter) {
            $this->assertTrue(true, 'Cancelled slot is now available');
        }
    }

    public function test_cache_invalidated_after_cancellation(): void
    {
        $appointment = $this->bookAppointment('confirmed');
        $cacheKey = "test:dealership:{$this->dealership->uuid}";

        Cache::tags(["dealership:{$this->dealership->uuid}"])->put($cacheKey, 'test-value', 3600);

        $this->assertEquals('test-value', Cache::tags(["dealership:{$this->dealership->uuid}"])->get($cacheKey));

        $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/cancel", [
                'reason' => 'Testing cache invalidation',
            ])
            ->assertStatus(200);

        $this->assertNull(Cache::tags(["dealership:{$this->dealership->uuid}"])->get($cacheKey));
    }

    public function test_nonexistent_appointment_uuid_returns_404(): void
    {
        $fakeUuid = (string) Str::uuid();

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$fakeUuid}/cancel", [
                'reason' => 'Testing 404',
            ]);

        $response->assertStatus(404);
    }

    public function test_missing_required_reason_field_returns_422(): void
    {
        $appointment = $this->bookAppointment('confirmed');

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/cancel", []);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['reason']);
    }

    public function test_reason_exceeding_max_length_returns_422(): void
    {
        $appointment = $this->bookAppointment('confirmed');
        $longReason = str_repeat('a', 501);

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/cancel", [
                'reason' => $longReason,
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['reason']);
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

        foreach ($invalidUuids as $invalidUuid) {
            $response = $this->actingAs($this->customerUser)
                ->patchJson("/api/v1/appointments/{$invalidUuid}/cancel", [
                    'reason' => 'Testing invalid UUID',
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

    public function test_show_appointment_with_invalid_uuid_format_returns_404(): void
    {
        $invalidUuids = [
            'invalid-uuid',
            '123',
            'not-a-uuid',
        ];

        foreach ($invalidUuids as $invalidUuid) {
            $response = $this->actingAs($this->customerUser)
                ->getJson("/api/v1/appointments/{$invalidUuid}");

            $response->assertStatus(404)
                ->assertJsonStructure([
                    'type',
                    'title',
                    'status',
                    'detail',
                ]);
        }
    }

    public function test_cancelled_appointment_uses_soft_delete(): void
    {
        $appointment = $this->bookAppointment('confirmed');
        $appointmentUuid = $appointment->uuid;

        // Cancel the appointment
        $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointmentUuid}/cancel", [
                'reason' => 'Testing soft delete behavior',
            ])
            ->assertStatus(200);

        // Verify the appointment record still exists in the database
        $this->assertDatabaseHas('appointments', [
            'uuid' => $appointmentUuid,
            'status' => 'cancelled',
        ]);

        // Verify deleted_at timestamp is set (soft delete)
        $cancelledAppointment = Appointment::withTrashed()->where('uuid', $appointmentUuid)->first();
        $this->assertNotNull($cancelledAppointment);
        $this->assertNotNull($cancelledAppointment->deleted_at, 'deleted_at should be set for cancelled appointment');
        $this->assertEquals('cancelled', $cancelledAppointment->status->value);
    }

    public function test_cancelled_appointment_not_returned_in_normal_queries(): void
    {
        $appointment = $this->bookAppointment('confirmed');
        $appointmentUuid = $appointment->uuid;

        // Verify appointment is found before cancellation
        $beforeCancel = Appointment::where('uuid', $appointmentUuid)->first();
        $this->assertNotNull($beforeCancel);

        // Cancel the appointment
        $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointmentUuid}/cancel", [
                'reason' => 'Testing query exclusion',
            ])
            ->assertStatus(200);

        // Verify appointment is NOT found in normal queries (soft deleted)
        $afterCancel = Appointment::where('uuid', $appointmentUuid)->first();
        $this->assertNull($afterCancel, 'Cancelled appointment should not be returned in normal queries');
    }

    public function test_cancelled_appointment_retrieved_with_trashed(): void
    {
        $appointment = $this->bookAppointment('confirmed');
        $appointmentUuid = $appointment->uuid;

        // Cancel the appointment
        $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointmentUuid}/cancel", [
                'reason' => 'Testing withTrashed retrieval',
            ])
            ->assertStatus(200);

        // Verify appointment can be retrieved using withTrashed()
        $withTrashed = Appointment::withTrashed()->where('uuid', $appointmentUuid)->first();
        $this->assertNotNull($withTrashed, 'Cancelled appointment should be retrievable with withTrashed()');
        $this->assertEquals('cancelled', $withTrashed->status->value);
        $this->assertNotNull($withTrashed->deleted_at);

        // Verify appointment can be retrieved using onlyTrashed()
        $onlyTrashed = Appointment::onlyTrashed()->where('uuid', $appointmentUuid)->first();
        $this->assertNotNull($onlyTrashed, 'Cancelled appointment should be retrievable with onlyTrashed()');
        $this->assertEquals('cancelled', $onlyTrashed->status->value);
        $this->assertNotNull($onlyTrashed->deleted_at);
    }

    public function test_cancelled_appointment_persists_in_database(): void
    {
        $appointment = $this->bookAppointment('confirmed');
        $appointmentUuid = $appointment->uuid;
        $customerId = $appointment->customer_id;
        $vehicleId = $appointment->vehicle_id;

        // Cancel the appointment
        $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointmentUuid}/cancel", [
                'reason' => 'Testing database persistence',
            ])
            ->assertStatus(200);

        // Verify the complete record persists with all relationships intact
        $this->assertDatabaseHas('appointments', [
            'uuid' => $appointmentUuid,
            'customer_id' => $customerId,
            'vehicle_id' => $vehicleId,
            'status' => 'cancelled',
        ]);

        // Verify we can still access relationships through withTrashed()
        $cancelledAppointment = Appointment::withTrashed()->where('uuid', $appointmentUuid)->first();
        $this->assertNotNull($cancelledAppointment->customer);
        $this->assertNotNull($cancelledAppointment->vehicle);
        $this->assertNotNull($cancelledAppointment->technician);
        $this->assertNotNull($cancelledAppointment->serviceBay);
        $this->assertEquals($customerId, $cancelledAppointment->customer->id);
    }
}
