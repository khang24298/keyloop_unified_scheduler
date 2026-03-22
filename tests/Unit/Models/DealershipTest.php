<?php

namespace Tests\Unit\Models;

use App\Models\Dealership;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DealershipTest extends TestCase
{
    use RefreshDatabase;

    public function test_uuid_is_auto_generated_on_creation(): void
    {
        $dealership = Dealership::create([
            'name' => 'Test Dealership',
            'timezone' => 'America/New_York',
        ]);

        $this->assertNotNull($dealership->uuid);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
            $dealership->uuid
        );
    }

    public function test_uuid_is_not_overwritten_if_provided(): void
    {
        $customUuid = '12345678-1234-1234-1234-123456789012';

        $dealership = Dealership::create([
            'uuid' => $customUuid,
            'name' => 'Test Dealership',
            'timezone' => 'UTC',
        ]);

        $this->assertEquals($customUuid, $dealership->uuid);
    }

    public function test_service_bays_relationship_returns_has_many(): void
    {
        $dealership = Dealership::create(['name' => 'Test', 'timezone' => 'UTC']);
        $this->assertInstanceOf(HasMany::class, $dealership->serviceBays());
    }

    public function test_technicians_relationship_returns_has_many(): void
    {
        $dealership = Dealership::create(['name' => 'Test', 'timezone' => 'UTC']);
        $this->assertInstanceOf(HasMany::class, $dealership->technicians());
    }

    public function test_appointments_relationship_returns_has_many(): void
    {
        $dealership = Dealership::create(['name' => 'Test', 'timezone' => 'UTC']);
        $this->assertInstanceOf(HasMany::class, $dealership->appointments());
    }

    public function test_integer_id_is_hidden_from_array(): void
    {
        $dealership = Dealership::create([
            'name' => 'Test Dealership',
            'timezone' => 'UTC',
        ]);

        $array = $dealership->toArray();

        $this->assertArrayNotHasKey('id', $array);
        $this->assertArrayHasKey('uuid', $array);
    }
}
