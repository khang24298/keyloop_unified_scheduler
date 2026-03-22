<?php

namespace Tests\Unit\Models;

use App\Models\ServiceType;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ServiceTypeTest extends TestCase
{
    use RefreshDatabase;

    public function test_uuid_is_auto_generated_on_creation(): void
    {
        $serviceType = ServiceType::create([
            'name' => 'Oil Change',
            'description' => 'Standard oil change service',
            'estimated_duration_minutes' => 30,
        ]);

        $this->assertNotNull($serviceType->uuid);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
            $serviceType->uuid
        );
    }

    public function test_uuid_is_not_overwritten_if_provided(): void
    {
        $customUuid = '12345678-1234-1234-1234-123456789012';

        $serviceType = ServiceType::create([
            'uuid' => $customUuid,
            'name' => 'Brake Service',
            'estimated_duration_minutes' => 90,
        ]);

        $this->assertEquals($customUuid, $serviceType->uuid);
    }

    public function test_estimated_duration_minutes_is_cast_to_integer(): void
    {
        $serviceType = ServiceType::create([
            'name' => 'Tire Rotation',
            'estimated_duration_minutes' => '45',
        ]);

        $this->assertIsInt($serviceType->estimated_duration_minutes);
        $this->assertEquals(45, $serviceType->estimated_duration_minutes);
    }

    public function test_technicians_relationship_returns_belongs_to_many(): void
    {
        $serviceType = ServiceType::create(['name' => 'Oil Change', 'estimated_duration_minutes' => 30]);
        $this->assertInstanceOf(BelongsToMany::class, $serviceType->technicians());
    }

    public function test_appointments_relationship_returns_has_many(): void
    {
        $serviceType = ServiceType::create(['name' => 'Oil Change', 'estimated_duration_minutes' => 30]);
        $this->assertInstanceOf(HasMany::class, $serviceType->appointments());
    }

    public function test_integer_id_is_hidden_from_array(): void
    {
        $serviceType = ServiceType::create([
            'name' => 'Oil Change',
            'estimated_duration_minutes' => 30,
        ]);

        $array = $serviceType->toArray();

        $this->assertArrayNotHasKey('id', $array);
        $this->assertArrayHasKey('uuid', $array);
    }
}
