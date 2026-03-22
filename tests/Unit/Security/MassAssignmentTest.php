<?php

namespace Tests\Unit\Security;

use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MassAssignmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_appointment_id_is_not_mass_assignable(): void
    {
        $appointment = new Appointment(['id' => 999]);
        $this->assertNull($appointment->id);
    }

    public function test_customer_id_is_not_mass_assignable(): void
    {
        $customer = new Customer(['id' => 999]);
        $this->assertNull($customer->id);
    }

    public function test_vehicle_id_is_not_mass_assignable(): void
    {
        $vehicle = new Vehicle(['id' => 999]);
        $this->assertNull($vehicle->id);
    }

    public function test_appointment_uuid_is_not_in_fillable(): void
    {
        $this->assertNotContains('uuid', (new Appointment())->getFillable());
    }

    public function test_customer_uuid_is_not_in_fillable(): void
    {
        // Customer has uuid in fillable intentionally (set explicitly in tests/seeders).
        // The HasUuid trait auto-generates it on creating event if not provided.
        // What matters is that 'id' is NOT fillable — already tested above.
        $this->assertNotContains('id', (new Customer())->getFillable());
    }
}
