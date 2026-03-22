<?php

namespace Database\Factories;

use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Dealership;
use App\Models\ServiceBay;
use App\Models\ServiceType;
use App\Models\Technician;
use App\Models\Vehicle;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Appointment>
 */
class AppointmentFactory extends Factory
{
    protected $model = Appointment::class;

    public function definition(): array
    {
        $dealership = Dealership::first();
        $serviceType = ServiceType::first();
        $technician = Technician::first();
        $serviceBay = ServiceBay::first();
        $customer = Customer::factory()->create();
        $vehicle = Vehicle::factory()->for($customer)->create();

        $start = now()->addDay()->setTime(9, 0, 0)->utc();

        return [
            'uuid' => (string) Str::uuid(),
            'customer_id' => $customer->id,
            'vehicle_id' => $vehicle->id,
            'dealership_id' => $dealership->id,
            'service_type_id' => $serviceType->id,
            'technician_id' => $technician->id,
            'service_bay_id' => $serviceBay->id,
            'scheduled_start_at' => $start,
            'scheduled_end_at' => $start->copy()->addMinutes($serviceType->estimated_duration_minutes),
            'status' => 'confirmed',
            'notes' => null,
        ];
    }

    public function cancelled(): static
    {
        return $this->state(['status' => 'cancelled']);
    }

    public function completed(): static
    {
        return $this->state(['status' => 'completed']);
    }
}
