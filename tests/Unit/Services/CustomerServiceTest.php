<?php

namespace Tests\Unit\Services;

use App\Models\Customer;
use App\Services\Domain\Customer\CustomerService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class CustomerServiceTest extends TestCase
{
    use RefreshDatabase;

    private CustomerService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new CustomerService;
    }

    public function test_register_creates_customer_with_uuid(): void
    {
        $customer = $this->service->register([
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'john@example.com',
            'phone' => '+1-555-0123',
            'password' => 'password123',
        ]);

        $this->assertInstanceOf(Customer::class, $customer);
        $this->assertNotNull($customer->uuid);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $customer->uuid
        );
        $this->assertDatabaseHas('customers', ['email' => 'john@example.com']);
    }

    public function test_find_by_uuid_caches_on_second_call(): void
    {
        $customer = Customer::factory()->create();

        Cache::flush();

        // First call — cache miss, hits DB
        $result1 = $this->service->findByUuid($customer->uuid);
        $this->assertEquals($customer->uuid, $result1->uuid);

        // Second call — should be served from cache
        $this->assertTrue(Cache::has("customer:{$customer->uuid}"));

        $result2 = $this->service->findByUuid($customer->uuid);
        $this->assertEquals($customer->uuid, $result2->uuid);
    }

    public function test_find_by_uuid_throws_for_nonexistent(): void
    {
        $this->expectException(ModelNotFoundException::class);

        $this->service->findByUuid('00000000-0000-0000-0000-000000000000');
    }

    public function test_find_by_uuid_throws_for_soft_deleted(): void
    {
        $customer = Customer::factory()->create();
        $customer->delete();

        $this->expectException(ModelNotFoundException::class);

        $this->service->findByUuid($customer->uuid);
    }

    public function test_update_invalidates_cache(): void
    {
        $customer = Customer::factory()->create();

        // Populate cache
        Cache::put("customer:{$customer->uuid}", $customer, 300);
        $this->assertTrue(Cache::has("customer:{$customer->uuid}"));

        $this->service->update($customer, ['phone' => '+1-999-9999']);

        $this->assertFalse(Cache::has("customer:{$customer->uuid}"));
    }

    public function test_update_only_updates_provided_fields(): void
    {
        $customer = Customer::factory()->create([
            'first_name' => 'John',
            'last_name' => 'Doe',
            'phone' => '+1-555-0123',
        ]);

        $updated = $this->service->update($customer, ['phone' => '+1-999-9999']);

        $this->assertEquals('John', $updated->first_name);
        $this->assertEquals('Doe', $updated->last_name);
        $this->assertEquals('+1-999-9999', $updated->phone);
    }

    public function test_update_does_not_change_email(): void
    {
        $customer = Customer::factory()->create(['email' => 'original@example.com']);

        // Email is not in the allowed update fields — service ignores it
        $updated = $this->service->update($customer, ['phone' => '+1-999-9999']);

        $this->assertEquals('original@example.com', $updated->email);
    }
}
