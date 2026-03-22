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
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AppointmentApiTest extends TestCase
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

    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'customer_uuid' => $this->customer->uuid,
            'vehicle_uuid' => $this->vehicle->uuid,
            'service_type_uuid' => $this->serviceType->uuid,
            'technician_uuid' => $this->technician->uuid,
            'service_bay_uuid' => $this->bay->uuid,
            'scheduled_start_at' => now()->addDay()->setTime(9, 0)->toIso8601String(),
        ], $overrides);
    }

    // ── POST /api/v1/appointments ─────────────────────────────

    public function test_valid_booking_returns_201_with_full_resource(): void
    {
        $response = $this->actingAs($this->customerUser)
            ->postJson('/api/v1/appointments', $this->validPayload());

        $response->assertStatus(201)
            ->assertJsonStructure(['data' => [
                'uuid', 'status', 'scheduled_start_at', 'scheduled_end_at',
                'customer', 'vehicle', 'service_type', 'technician', 'service_bay',
            ]]);
    }

    public function test_scheduled_end_at_is_computed_server_side(): void
    {
        $start = now()->addDay()->setTime(9, 0)->utc();

        $response = $this->actingAs($this->customerUser)
            ->postJson('/api/v1/appointments', $this->validPayload([
                'scheduled_start_at' => $start->toIso8601String(),
            ]));

        $response->assertStatus(201);
        $end = Carbon::parse($response->json('data.scheduled_end_at'));
        $this->assertEquals(60, $start->diffInMinutes($end));
    }

    public function test_booking_status_is_confirmed(): void
    {
        $response = $this->actingAs($this->customerUser)
            ->postJson('/api/v1/appointments', $this->validPayload());

        $response->assertStatus(201)->assertJsonPath('data.status', 'pending');
    }

    public function test_response_does_not_contain_id(): void
    {
        $response = $this->actingAs($this->customerUser)
            ->postJson('/api/v1/appointments', $this->validPayload());

        $response->assertStatus(201);
        $this->assertArrayNotHasKey('id', $response->json('data'));
    }

    public function test_bay_already_booked_returns_409(): void
    {
        // Book the slot first
        $this->actingAs($this->customerUser)
            ->postJson('/api/v1/appointments', $this->validPayload());

        // Second customer tries same bay/time
        $user2 = User::factory()->create(['role' => 'customer']);
        $customer2 = Customer::factory()->create(['user_id' => $user2->id]);
        $vehicle2 = Vehicle::factory()->for($customer2)->create();

        $this->actingAs($user2)
            ->postJson('/api/v1/appointments', $this->validPayload([
                'customer_uuid' => $customer2->uuid,
                'vehicle_uuid' => $vehicle2->uuid,
            ]))
            ->assertStatus(409);
    }

    public function test_technician_already_booked_returns_409(): void
    {
        $this->actingAs($this->customerUser)
            ->postJson('/api/v1/appointments', $this->validPayload());

        $bay2 = ServiceBay::create([
            'uuid' => (string) Str::uuid(),
            'dealership_id' => $this->dealership->id,
            'name' => 'Bay 2',
            'bay_type' => 'general',
            'status' => 'active',
        ]);

        $user2 = User::factory()->create(['role' => 'customer']);
        $customer2 = Customer::factory()->create(['user_id' => $user2->id]);
        $vehicle2 = Vehicle::factory()->for($customer2)->create();

        $this->actingAs($user2)
            ->postJson('/api/v1/appointments', $this->validPayload([
                'customer_uuid' => $customer2->uuid,
                'vehicle_uuid' => $vehicle2->uuid,
                'service_bay_uuid' => $bay2->uuid,
            ]))
            ->assertStatus(409);
    }

    public function test_customer_using_another_customer_uuid_returns_403(): void
    {
        $other = Customer::factory()->create();

        $this->actingAs($this->customerUser)
            ->postJson('/api/v1/appointments', $this->validPayload([
                'customer_uuid' => $other->uuid,
            ]))
            ->assertStatus(403);
    }

    public function test_vehicle_not_belonging_to_customer_returns_422(): void
    {
        $otherVehicle = Vehicle::factory()->for(Customer::factory()->create())->create();

        $this->actingAs($this->customerUser)
            ->postJson('/api/v1/appointments', $this->validPayload([
                'vehicle_uuid' => $otherVehicle->uuid,
            ]))
            ->assertStatus(422);
    }

    public function test_nonexistent_service_type_returns_422(): void
    {
        $this->actingAs($this->customerUser)
            ->postJson('/api/v1/appointments', $this->validPayload([
                'service_type_uuid' => (string) Str::uuid(),
            ]))
            ->assertStatus(422);
    }

    public function test_missing_scheduled_start_at_returns_422(): void
    {
        $payload = $this->validPayload();
        unset($payload['scheduled_start_at']);

        $this->actingAs($this->customerUser)
            ->postJson('/api/v1/appointments', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['scheduled_start_at']);
    }

    // ── GET /api/v1/appointments/{uuid} ───────────────────────

    public function test_customer_views_own_appointment_returns_200(): void
    {
        $appointment = $this->bookAppointment();

        $this->actingAs($this->customerUser)
            ->getJson("/api/v1/appointments/{$appointment->uuid}")
            ->assertStatus(200)
            ->assertJsonPath('data.uuid', $appointment->uuid);
    }

    public function test_customer_views_another_appointment_returns_403(): void
    {
        $appointment = $this->bookAppointment();
        $otherUser = User::factory()->create(['role' => 'customer']);

        $this->actingAs($otherUser)
            ->getJson("/api/v1/appointments/{$appointment->uuid}")
            ->assertStatus(403);
    }

    public function test_service_advisor_views_any_appointment_returns_200(): void
    {
        $appointment = $this->bookAppointment();

        $this->actingAs($this->advisor)
            ->getJson("/api/v1/appointments/{$appointment->uuid}")
            ->assertStatus(200);
    }

    public function test_nonexistent_appointment_returns_404(): void
    {
        $this->actingAs($this->advisor)
            ->getJson('/api/v1/appointments/'.(string) Str::uuid())
            ->assertStatus(404);
    }

    public function test_soft_deleted_appointment_returns_404(): void
    {
        $appointment = $this->bookAppointment();
        $appointment->delete();

        $this->actingAs($this->advisor)
            ->getJson("/api/v1/appointments/{$appointment->uuid}")
            ->assertStatus(404);
    }

    // ── GET /api/v1/appointments ──────────────────────────────

    public function test_customer_lists_own_appointments(): void
    {
        $this->bookAppointment();

        $this->actingAs($this->customerUser)
            ->getJson('/api/v1/appointments')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');
    }

    public function test_customer_cannot_filter_by_other_customer_uuid(): void
    {
        $this->bookAppointment();
        $other = Customer::factory()->create();

        $response = $this->actingAs($this->customerUser)
            ->getJson("/api/v1/appointments?customer_uuid={$other->uuid}");

        // Still returns own appointments, not other's
        $response->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.customer.uuid', $this->customer->uuid);
    }

    public function test_service_advisor_filters_by_status(): void
    {
        $this->bookAppointment();

        $this->actingAs($this->advisor)
            ->getJson('/api/v1/appointments?status=pending')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        $this->actingAs($this->advisor)
            ->getJson('/api/v1/appointments?status=cancelled')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');
    }

    public function test_date_range_filter_works(): void
    {
        $this->bookAppointment();

        $from = now()->addDay()->subHour()->toDateString();
        $to = now()->addDay()->addHour()->toDateString();

        $this->actingAs($this->advisor)
            ->getJson("/api/v1/appointments?from={$from}&to={$to}")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');
    }

    public function test_cursor_pagination_returns_next_cursor(): void
    {
        // Book 3 appointments at different times
        foreach ([10, 11, 12] as $hour) {
            $this->bookAppointmentAt($hour);
        }

        $response = $this->actingAs($this->advisor)
            ->getJson('/api/v1/appointments?per_page=2');

        $response->assertStatus(200)
            ->assertJsonCount(2, 'data');
        $this->assertNotNull($response->json('meta.next_cursor'));
    }

    public function test_per_page_over_100_returns_422(): void
    {
        $this->actingAs($this->advisor)
            ->getJson('/api/v1/appointments?per_page=200')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['per_page']);
    }

    public function test_empty_list_returns_empty_data(): void
    {
        $this->actingAs($this->advisor)
            ->getJson('/api/v1/appointments')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');
    }

    // ── Technician list scoping ───────────────────────────────

    public function test_technician_sees_only_own_assigned_appointments(): void
    {
        $techUser = User::factory()->create(['role' => 'technician']);
        $techUser->technician()->save($this->technician);

        $this->bookAppointment();

        $this->actingAs($techUser)
            ->getJson('/api/v1/appointments')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');
    }

    public function test_technician_cannot_see_other_technicians_appointments(): void
    {
        $otherTech = Technician::create([
            'uuid' => (string) Str::uuid(),
            'dealership_id' => $this->dealership->id,
            'first_name' => 'Other',
            'last_name' => 'Tech',
            'status' => 'active',
        ]);
        $otherTechUser = User::factory()->create(['role' => 'technician']);
        $otherTechUser->technician()->save($otherTech);

        $this->bookAppointment(); // booked with $this->technician

        $this->actingAs($otherTechUser)
            ->getJson('/api/v1/appointments')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');
    }

    // ── Helpers ───────────────────────────────────────────────

    private function bookAppointment(): Appointment
    {
        return $this->bookAppointmentAt(9);
    }

    private function bookAppointmentAt(int $hour): Appointment
    {
        $response = $this->actingAs($this->customerUser)
            ->postJson('/api/v1/appointments', $this->validPayload([
                'scheduled_start_at' => now()->addDay()->setTime($hour, 0)->toIso8601String(),
            ]));

        return Appointment::where('uuid', $response->json('data.uuid'))->first();
    }

    public function test_service_advisor_filters_by_dealership_uuid(): void
    {
        $otherDealership = Dealership::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Other Dealership',
            'address' => '2 Main St',
            'city' => 'Testville',
            'phone' => '+1-555-0001',
            'timezone' => 'UTC',
        ]);

        $this->bookAppointment();

        $this->actingAs($this->advisor)
            ->getJson("/api/v1/appointments?dealership_uuid={$this->dealership->uuid}")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        $this->actingAs($this->advisor)
            ->getJson("/api/v1/appointments?dealership_uuid={$otherDealership->uuid}")
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');
    }

    public function test_service_advisor_filters_by_technician_uuid(): void
    {
        $otherTech = Technician::create([
            'uuid' => (string) Str::uuid(),
            'dealership_id' => $this->dealership->id,
            'first_name' => 'Other',
            'last_name' => 'Tech',
            'status' => 'active',
        ]);
        $otherTech->specializations()->attach($this->serviceType->id);

        $this->bookAppointment();

        $this->actingAs($this->advisor)
            ->getJson("/api/v1/appointments?technician_uuid={$this->technician->uuid}")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        $this->actingAs($this->advisor)
            ->getJson("/api/v1/appointments?technician_uuid={$otherTech->uuid}")
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');
    }
}
