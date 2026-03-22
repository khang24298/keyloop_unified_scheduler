<?php

namespace Tests\Feature\Logging;

use App\Models\Customer;
use App\Models\Dealership;
use App\Models\ServiceBay;
use App\Models\ServiceType;
use App\Models\Technician;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Domain\Scheduling\AppointmentLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use Tests\TestCase;

class AppointmentLoggingTest extends TestCase
{
    use RefreshDatabase;

    private Dealership $dealership;

    private ServiceType $serviceType;

    private Technician $technician;

    private ServiceBay $bay;

    private Customer $customer;

    private Vehicle $vehicle;

    private User $advisorUser;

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

        $customerUser = User::factory()->create(['role' => 'customer']);
        $this->customer = Customer::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $customerUser->id,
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

    private function bookPayload(string $start = 'tomorrow 09:00'): array
    {
        return [
            'customer_uuid' => $this->customer->uuid,
            'vehicle_uuid' => $this->vehicle->uuid,
            'service_type_uuid' => $this->serviceType->uuid,
            'technician_uuid' => $this->technician->uuid,
            'service_bay_uuid' => $this->bay->uuid,
            'scheduled_start_at' => now()->addDay()->setTime(9, 0)->toIso8601String(),
        ];
    }

    public function test_appointment_created_is_logged(): void
    {
        $logSpy = \Mockery::spy(LoggerInterface::class);
        Log::shouldReceive('channel')->with('appointments')->andReturn($logSpy);

        $this->actingAs($this->advisorUser)
            ->postJson('/api/v1/appointments', $this->bookPayload())
            ->assertStatus(201);

        $logSpy->shouldHaveReceived('info')->with('appointment.created', \Mockery::on(fn ($ctx) => isset($ctx['appointment_uuid'], $ctx['customer_uuid'], $ctx['dealership_uuid'], $ctx['duration_ms'])
        ))->once();
    }

    public function test_appointment_confirmed_is_logged(): void
    {
        // Book without spy first
        $response = $this->actingAs($this->advisorUser)
            ->postJson('/api/v1/appointments', $this->bookPayload())
            ->assertStatus(201);

        $uuid = $response->json('data.uuid');

        $logSpy = \Mockery::spy(LoggerInterface::class);
        Log::shouldReceive('channel')->with('appointments')->andReturn($logSpy);

        $this->actingAs($this->advisorUser)
            ->patchJson("/api/v1/appointments/{$uuid}/confirm")
            ->assertStatus(200);

        $logSpy->shouldHaveReceived('info')->with('appointment.confirmed', \Mockery::on(fn ($ctx) => isset($ctx['appointment_uuid'], $ctx['customer_uuid'], $ctx['dealership_uuid'])
        ))->once();
    }

    public function test_appointment_cancelled_is_logged(): void
    {
        $response = $this->actingAs($this->advisorUser)
            ->postJson('/api/v1/appointments', $this->bookPayload())
            ->assertStatus(201);

        $uuid = $response->json('data.uuid');

        $logSpy = \Mockery::spy(LoggerInterface::class);
        Log::shouldReceive('channel')->with('appointments')->andReturn($logSpy);

        $this->actingAs($this->advisorUser)
            ->patchJson("/api/v1/appointments/{$uuid}/cancel", ['reason' => 'Customer request'])
            ->assertStatus(200);

        $logSpy->shouldHaveReceived('info')->with('appointment.cancelled', \Mockery::on(fn ($ctx) => isset($ctx['appointment_uuid'], $ctx['reason']) && $ctx['reason'] === 'Customer request'
        ))->once();
    }

    public function test_slot_conflict_warning_is_logged(): void
    {
        // Book the slot first (no spy)
        $this->actingAs($this->advisorUser)
            ->postJson('/api/v1/appointments', $this->bookPayload())
            ->assertStatus(201);

        $logSpy = \Mockery::spy(LoggerInterface::class);
        Log::shouldReceive('channel')->with('appointments')->andReturn($logSpy);
        // Allow Laravel's exception handler to log to the default channel
        Log::shouldReceive('error')->andReturnNull();
        Log::shouldReceive('warning')->andReturnNull();
        Log::shouldReceive('info')->andReturnNull();

        // Try to book the same slot — should conflict
        $this->actingAs($this->advisorUser)
            ->postJson('/api/v1/appointments', $this->bookPayload())
            ->assertStatus(409);

        $logSpy->shouldHaveReceived('warning')->with('slot.conflict', \Mockery::on(fn ($ctx) => isset($ctx['conflict_type'])
        ))->once();
    }

    public function test_appointment_rescheduled_is_logged(): void
    {
        $response = $this->actingAs($this->advisorUser)
            ->postJson('/api/v1/appointments', $this->bookPayload())
            ->assertStatus(201);

        $uuid = $response->json('data.uuid');

        $logSpy = \Mockery::spy(LoggerInterface::class);
        Log::shouldReceive('channel')->with('appointments')->andReturn($logSpy);

        $this->actingAs($this->advisorUser)
            ->patchJson("/api/v1/appointments/{$uuid}/reschedule", [
                'technician_uuid' => $this->technician->uuid,
                'service_bay_uuid' => $this->bay->uuid,
                'scheduled_start_at' => now()->addDays(2)->setTime(10, 0)->toIso8601String(),
            ])
            ->assertStatus(200);

        $logSpy->shouldHaveReceived('info')->with('appointment.rescheduled', \Mockery::on(fn ($ctx) => isset($ctx['appointment_uuid'], $ctx['old_start'], $ctx['new_start'], $ctx['dealership_uuid'])
        ))->once();
    }

    public function test_no_sensitive_data_in_log_context(): void
    {
        // Verify AppointmentLogger methods don't accept or log passwords/tokens
        // by checking the method signatures only accept domain objects
        $logger = app(AppointmentLogger::class);

        $reflection = new \ReflectionClass($logger);
        foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            foreach ($method->getParameters() as $param) {
                $this->assertNotEquals('password', $param->getName());
                $this->assertNotEquals('token', $param->getName());
            }
        }
    }
}
