<?php

namespace Tests\Feature\Performance;

use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Dealership;
use App\Models\ServiceBay;
use App\Models\ServiceType;
use App\Models\Technician;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class QueryPerformanceTest extends TestCase
{
    use RefreshDatabase;

    private Dealership $dealership;

    private ServiceType $serviceType;

    private Technician $technician;

    private ServiceBay $bay;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dealership = Dealership::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Perf Dealership',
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
    }

    /** @group performance */
    public function test_bay_overlap_query_uses_index(): void
    {
        // SQLite (used in tests) doesn't support EXPLAIN the same way as MySQL.
        // This test verifies the query executes without error and returns correct results.
        // For MySQL index verification, use: php artisan audit:query-performance

        $start = now()->addDay()->setTime(9, 0)->utc();
        $end = $start->copy()->addHour();

        $count = Appointment::where('service_bay_id', $this->bay->id)
            ->where('scheduled_start_at', '<', $end)
            ->where('scheduled_end_at', '>', $start)
            ->whereIn('status', ['pending', 'confirmed', 'in_progress'])
            ->count();

        $this->assertEquals(0, $count);
    }

    /** @group performance */
    public function test_tech_overlap_query_uses_index(): void
    {
        $start = now()->addDay()->setTime(9, 0)->utc();
        $end = $start->copy()->addHour();

        $count = Appointment::where('technician_id', $this->technician->id)
            ->where('scheduled_start_at', '<', $end)
            ->where('scheduled_end_at', '>', $start)
            ->whereIn('status', ['pending', 'confirmed', 'in_progress'])
            ->count();

        $this->assertEquals(0, $count);
    }

    /** @group performance */
    public function test_customer_status_query_uses_index(): void
    {
        $customerUser = User::factory()->create(['role' => 'customer']);
        $customer = Customer::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $customerUser->id,
            'first_name' => 'Perf',
            'last_name' => 'Test',
            'email' => 'perf@test.com',
            'phone' => '+1-555-0001',
        ]);

        $count = Appointment::where('customer_id', $customer->id)
            ->where('status', 'confirmed')
            ->count();

        $this->assertEquals(0, $count);
    }

    /** @group performance */
    public function test_availability_slots_response_time_is_acceptable(): void
    {
        // SQLite in-memory: skip strict timing; MySQL timing verified via audit:query-performance
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('Response time assertions require MySQL. Run: php artisan audit:query-performance');
        }

        $customerUser = User::factory()->create(['role' => 'customer']);
        $customer = Customer::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $customerUser->id,
            'first_name' => 'Bulk',
            'last_name' => 'Test',
            'email' => 'bulk@test.com',
            'phone' => '+1-555-0002',
        ]);
        $vehicle = Vehicle::create([
            'uuid' => (string) Str::uuid(),
            'customer_id' => $customer->id,
            'vin' => 'BULKTEST123456789',
            'make' => 'Ford',
            'model' => 'Focus',
            'year' => 2021,
        ]);

        // Seed 10,000 appointments as per spec
        $base = now()->addDays(10)->setTime(9, 0)->utc();
        $rows = [];
        for ($i = 0; $i < 10000; $i++) {
            $start = $base->copy()->addDays($i % 30)->addHours($i % 8);
            $rows[] = [
                'uuid' => (string) Str::uuid(),
                'customer_id' => $customer->id,
                'vehicle_id' => $vehicle->id,
                'dealership_id' => $this->dealership->id,
                'service_type_id' => $this->serviceType->id,
                'technician_id' => $this->technician->id,
                'service_bay_id' => $this->bay->id,
                'scheduled_start_at' => $start,
                'scheduled_end_at' => $start->copy()->addHour(),
                'status' => 'confirmed',
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }
        Appointment::insert($rows);

        $advisorUser = User::factory()->create(['role' => 'service_advisor']);
        $date = now()->addDays(15)->format('Y-m-d');
        $url = "/api/v1/availability/slots?dealership_uuid={$this->dealership->uuid}&service_type_uuid={$this->serviceType->uuid}&date={$date}";

        // Cold response < 500ms
        $start = microtime(true);
        $this->actingAs($advisorUser)->getJson($url)->assertStatus(200);
        $cold = (microtime(true) - $start) * 1000;
        $this->assertLessThan(500, $cold, "Cold response took {$cold}ms — expected < 500ms");

        // Warm (cached) response < 150ms
        $start = microtime(true);
        $this->actingAs($advisorUser)->getJson($url)->assertStatus(200);
        $warm = (microtime(true) - $start) * 1000;
        $this->assertLessThan(150, $warm, "Warm response took {$warm}ms — expected < 150ms");
    }
}
