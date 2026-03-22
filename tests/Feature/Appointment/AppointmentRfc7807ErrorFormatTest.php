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
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * RFC 7807 Error Format Validation Tests
 *
 * This test suite validates that ALL error responses from appointment
 * cancel and reschedule endpoints conform to RFC 7807 Problem Details format.
 *
 * RFC 7807 Requirements:
 * - All error responses must include: type, title, status, detail
 * - Type URIs must be valid HTTPS URIs (config('app.url') . '/errors/{error-type})
 * - HTTP status code must match the status field in response body
 * - Validation errors (422) must include an errors field with field-level error map
 * - No stack traces in production (when APP_DEBUG=false)
 */
class AppointmentRfc7807ErrorFormatTest extends TestCase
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

    private User $otherCustomerUser;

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

        $otherCustomer = Customer::factory()->create();
        $this->otherCustomerUser = User::factory()->create(['role' => 'customer']);
        $this->otherCustomerUser->customer()->save($otherCustomer);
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

    /**
     * Assert that response conforms to RFC 7807 Problem Details format
     */
    private function assertRfc7807Format(
        $response,
        int $expectedStatus,
        ?string $expectedType = null,
        ?string $expectedTitle = null,
        bool $shouldHaveErrors = false
    ): void {
        // Assert HTTP status code
        $response->assertStatus($expectedStatus);

        // Assert required RFC 7807 fields are present
        $response->assertJsonStructure([
            'type',
            'title',
            'status',
            'detail',
        ]);

        $json = $response->json();

        // Assert type is a valid URI starting with the configured app URL
        $appUrl = config('app.url');
        $this->assertStringStartsWith($appUrl, $json['type'], 'Type must start with configured app URL');
        $this->assertStringContainsString('/errors/', $json['type'], 'Type URI must follow pattern');

        // Assert title is non-empty string
        $this->assertIsString($json['title']);
        $this->assertNotEmpty($json['title']);

        // Assert status matches HTTP status code
        $this->assertEquals($expectedStatus, $json['status'], 'Status field must match HTTP status code');

        // Assert detail is a string (may be empty for some 403 errors)
        $this->assertIsString($json['detail']);

        // Assert specific type URI if provided
        if ($expectedType !== null) {
            $this->assertEquals($expectedType, $json['type']);
        }

        // Assert specific title if provided
        if ($expectedTitle !== null) {
            $this->assertEquals($expectedTitle, $json['title']);
        }

        // Assert errors field for validation errors (422)
        if ($shouldHaveErrors) {
            $this->assertArrayHasKey('errors', $json, 'Validation errors (422) must include errors field');
            $this->assertIsArray($json['errors']);
            $this->assertNotEmpty($json['errors']);
        }

        // Assert no stack traces in production mode
        if (! config('app.debug')) {
            $this->assertArrayNotHasKey('debug', $json, 'Production responses must not include debug information');
            $this->assertArrayNotHasKey('exception', $json, 'Production responses must not include exception class');
            $this->assertArrayNotHasKey('file', $json, 'Production responses must not include file path');
            $this->assertArrayNotHasKey('line', $json, 'Production responses must not include line number');
            $this->assertArrayNotHasKey('trace', $json, 'Production responses must not include stack trace');
        }
    }

    // ========================================
    // 404 NOT FOUND ERRORS
    // ========================================

    public function test_cancel_nonexistent_appointment_returns_404_rfc7807(): void
    {
        $fakeUuid = (string) Str::uuid();

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$fakeUuid}/cancel", [
                'reason' => 'Testing 404',
            ]);

        $this->assertRfc7807Format(
            $response,
            404,
            config('app.url') . '/errors/not-found',
            'Not Found'
        );
    }

    public function test_cancel_invalid_uuid_format_returns_404_rfc7807(): void
    {
        $response = $this->actingAs($this->customerUser)
            ->patchJson('/api/v1/appointments/invalid-uuid/cancel', [
                'reason' => 'Testing invalid UUID',
            ]);

        $this->assertRfc7807Format(
            $response,
            404,
            config('app.url') . '/errors/not-found',
            'Not Found'
        );
    }

    public function test_reschedule_nonexistent_appointment_returns_404_rfc7807(): void
    {
        $fakeUuid = (string) Str::uuid();
        $newStartTime = now()->addDays(2)->setTime(14, 0);

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$fakeUuid}/reschedule", [
                'technician_uuid' => $this->technician2->uuid,
                'service_bay_uuid' => $this->bay2->uuid,
                'scheduled_start_at' => $newStartTime->toIso8601String(),
            ]);

        $this->assertRfc7807Format(
            $response,
            404,
            config('app.url') . '/errors/not-found',
            'Not Found'
        );
    }

    public function test_reschedule_invalid_uuid_format_returns_404_rfc7807(): void
    {
        $newStartTime = now()->addDays(2)->setTime(14, 0);

        $response = $this->actingAs($this->customerUser)
            ->patchJson('/api/v1/appointments/invalid-uuid/reschedule', [
                'technician_uuid' => $this->technician2->uuid,
                'service_bay_uuid' => $this->bay2->uuid,
                'scheduled_start_at' => $newStartTime->toIso8601String(),
            ]);

        $this->assertRfc7807Format(
            $response,
            404,
            config('app.url') . '/errors/not-found',
            'Not Found'
        );
    }

    public function test_reschedule_invalid_technician_uuid_returns_404_rfc7807(): void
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

        $this->assertRfc7807Format(
            $response,
            404,
            config('app.url') . '/errors/not-found',
            'Not Found'
        );
    }

    public function test_reschedule_invalid_service_bay_uuid_returns_404_rfc7807(): void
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

        $this->assertRfc7807Format(
            $response,
            404,
            config('app.url') . '/errors/not-found',
            'Not Found'
        );
    }

    // ========================================
    // 422 VALIDATION ERRORS
    // ========================================

    public function test_cancel_missing_reason_returns_422_rfc7807_with_errors(): void
    {
        $appointment = $this->bookAppointment('confirmed');

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/cancel", []);

        $this->assertRfc7807Format(
            $response,
            422,
            config('app.url') . '/errors/validation',
            'Validation Error',
            true
        );

        $response->assertJsonValidationErrors(['reason']);
    }

    public function test_cancel_reason_exceeding_max_length_returns_422_rfc7807_with_errors(): void
    {
        $appointment = $this->bookAppointment('confirmed');
        $longReason = str_repeat('a', 501);

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/cancel", [
                'reason' => $longReason,
            ]);

        $this->assertRfc7807Format(
            $response,
            422,
            config('app.url') . '/errors/validation',
            'Validation Error',
            true
        );

        $response->assertJsonValidationErrors(['reason']);
    }

    public function test_cancel_already_cancelled_returns_422_rfc7807(): void
    {
        $appointment = $this->bookAppointment('cancelled');

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/cancel", [
                'reason' => 'Trying to cancel again',
            ]);

        $this->assertRfc7807Format(
            $response,
            422,
            config('app.url') . '/errors/invalid-state',
            'Invalid State Transition'
        );
    }

    public function test_cancel_completed_appointment_returns_422_rfc7807(): void
    {
        $appointment = $this->bookAppointment('completed');

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/cancel", [
                'reason' => 'Trying to cancel completed',
            ]);

        $this->assertRfc7807Format(
            $response,
            422,
            config('app.url') . '/errors/invalid-state',
            'Invalid State Transition'
        );
    }

    public function test_reschedule_missing_required_fields_returns_422_rfc7807_with_errors(): void
    {
        $appointment = $this->bookAppointment('confirmed');

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/reschedule", []);

        $this->assertRfc7807Format(
            $response,
            422,
            config('app.url') . '/errors/validation',
            'Validation Error',
            true
        );

        $response->assertJsonValidationErrors(['technician_uuid', 'service_bay_uuid', 'scheduled_start_at']);
    }

    public function test_reschedule_missing_technician_uuid_returns_422_rfc7807_with_errors(): void
    {
        $appointment = $this->bookAppointment('confirmed');
        $newStartTime = now()->addDays(2)->setTime(14, 0);

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/reschedule", [
                'service_bay_uuid' => $this->bay2->uuid,
                'scheduled_start_at' => $newStartTime->toIso8601String(),
            ]);

        $this->assertRfc7807Format(
            $response,
            422,
            config('app.url') . '/errors/validation',
            'Validation Error',
            true
        );

        $response->assertJsonValidationErrors(['technician_uuid']);
    }

    public function test_reschedule_missing_service_bay_uuid_returns_422_rfc7807_with_errors(): void
    {
        $appointment = $this->bookAppointment('confirmed');
        $newStartTime = now()->addDays(2)->setTime(14, 0);

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/reschedule", [
                'technician_uuid' => $this->technician2->uuid,
                'scheduled_start_at' => $newStartTime->toIso8601String(),
            ]);

        $this->assertRfc7807Format(
            $response,
            422,
            config('app.url') . '/errors/validation',
            'Validation Error',
            true
        );

        $response->assertJsonValidationErrors(['service_bay_uuid']);
    }

    public function test_reschedule_missing_scheduled_start_at_returns_422_rfc7807_with_errors(): void
    {
        $appointment = $this->bookAppointment('confirmed');

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/reschedule", [
                'technician_uuid' => $this->technician2->uuid,
                'service_bay_uuid' => $this->bay2->uuid,
            ]);

        $this->assertRfc7807Format(
            $response,
            422,
            config('app.url') . '/errors/validation',
            'Validation Error',
            true
        );

        $response->assertJsonValidationErrors(['scheduled_start_at']);
    }

    public function test_reschedule_past_time_returns_422_rfc7807_with_errors(): void
    {
        $appointment = $this->bookAppointment('confirmed');
        $pastTime = now()->subDay();

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/reschedule", [
                'technician_uuid' => $this->technician2->uuid,
                'service_bay_uuid' => $this->bay2->uuid,
                'scheduled_start_at' => $pastTime->toIso8601String(),
            ]);

        $this->assertRfc7807Format(
            $response,
            422,
            config('app.url') . '/errors/validation',
            'Validation Error',
            true
        );

        $response->assertJsonValidationErrors(['scheduled_start_at']);
    }

    public function test_reschedule_cancelled_appointment_returns_422_rfc7807(): void
    {
        $appointment = $this->bookAppointment('cancelled');
        $newStartTime = now()->addDays(2)->setTime(14, 0);

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/reschedule", [
                'technician_uuid' => $this->technician2->uuid,
                'service_bay_uuid' => $this->bay2->uuid,
                'scheduled_start_at' => $newStartTime->toIso8601String(),
            ]);

        $this->assertRfc7807Format(
            $response,
            422,
            config('app.url') . '/errors/invalid-state',
            'Invalid State Transition'
        );
    }

    public function test_reschedule_completed_appointment_returns_422_rfc7807(): void
    {
        $appointment = $this->bookAppointment('completed');
        $newStartTime = now()->addDays(2)->setTime(14, 0);

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/reschedule", [
                'technician_uuid' => $this->technician2->uuid,
                'service_bay_uuid' => $this->bay2->uuid,
                'scheduled_start_at' => $newStartTime->toIso8601String(),
            ]);

        $this->assertRfc7807Format(
            $response,
            422,
            config('app.url') . '/errors/invalid-state',
            'Invalid State Transition'
        );
    }

    // ========================================
    // 403 FORBIDDEN ERRORS
    // ========================================

    public function test_cancel_another_customers_appointment_returns_403_rfc7807(): void
    {
        $appointment = $this->bookAppointment('confirmed');

        $response = $this->actingAs($this->otherCustomerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/cancel", [
                'reason' => 'Unauthorized attempt',
            ]);

        // Note: abort(403) creates HttpException, not AccessDeniedHttpException
        // So it falls through to generic handler with type: http-403
        $this->assertRfc7807Format(
            $response,
            403
        );

        // Verify it's a valid RFC 7807 response with proper structure
        $json = $response->json();
        $this->assertStringContainsString('forbidden', $json['type']);
    }

    public function test_reschedule_another_customers_appointment_returns_403_rfc7807(): void
    {
        $appointment = $this->bookAppointment('confirmed');
        $newStartTime = now()->addDays(2)->setTime(14, 0);

        $response = $this->actingAs($this->otherCustomerUser)
            ->patchJson("/api/v1/appointments/{$appointment->uuid}/reschedule", [
                'technician_uuid' => $this->technician2->uuid,
                'service_bay_uuid' => $this->bay2->uuid,
                'scheduled_start_at' => $newStartTime->toIso8601String(),
            ]);

        // Note: abort(403) creates HttpException, not AccessDeniedHttpException
        // So it falls through to generic handler with type: http-403
        $this->assertRfc7807Format(
            $response,
            403
        );

        // Verify it's a valid RFC 7807 response with proper structure
        $json = $response->json();
        $this->assertStringContainsString('forbidden', $json['type']);
    }

    // ========================================
    // 409 CONFLICT ERRORS
    // ========================================

    public function test_reschedule_conflicting_bay_slot_returns_409_rfc7807(): void
    {
        $firstAppointment = $this->bookAppointment('confirmed', now()->addDays(2)->setTime(10, 0)->toIso8601String());
        $secondAppointment = $this->bookAppointment('confirmed', now()->addDays(3)->setTime(14, 0)->toIso8601String());

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$secondAppointment->uuid}/reschedule", [
                'technician_uuid' => $this->technician2->uuid,
                'service_bay_uuid' => $this->bay->uuid,
                'scheduled_start_at' => $firstAppointment->scheduled_start_at->toIso8601String(),
            ]);

        $this->assertRfc7807Format(
            $response,
            409,
            config('app.url') . '/errors/slot-unavailable',
            'Slot Unavailable'
        );
    }

    public function test_reschedule_conflicting_technician_slot_returns_409_rfc7807(): void
    {
        $firstAppointment = $this->bookAppointment('confirmed', now()->addDays(2)->setTime(10, 0)->toIso8601String());
        $secondAppointment = $this->bookAppointment('confirmed', now()->addDays(3)->setTime(14, 0)->toIso8601String());

        $response = $this->actingAs($this->customerUser)
            ->patchJson("/api/v1/appointments/{$secondAppointment->uuid}/reschedule", [
                'technician_uuid' => $this->technician->uuid,
                'service_bay_uuid' => $this->bay2->uuid,
                'scheduled_start_at' => $firstAppointment->scheduled_start_at->toIso8601String(),
            ]);

        $this->assertRfc7807Format(
            $response,
            409,
            config('app.url') . '/errors/slot-unavailable',
            'Slot Unavailable'
        );
    }

    // ========================================
    // COMPREHENSIVE RFC 7807 VALIDATION
    // ========================================

    public function test_all_error_responses_have_valid_type_uri_format(): void
    {
        $appointment = $this->bookAppointment('confirmed');
        $fakeUuid = (string) Str::uuid();

        $errorScenarios = [
            // 404 errors
            ['method' => 'cancel', 'uuid' => $fakeUuid, 'data' => ['reason' => 'test']],
            ['method' => 'cancel', 'uuid' => 'invalid-uuid', 'data' => ['reason' => 'test']],
            ['method' => 'reschedule', 'uuid' => $fakeUuid, 'data' => [
                'technician_uuid' => $this->technician->uuid,
                'service_bay_uuid' => $this->bay->uuid,
                'scheduled_start_at' => now()->addDay()->toIso8601String(),
            ]],

            // 422 errors
            ['method' => 'cancel', 'uuid' => $appointment->uuid, 'data' => []],
            ['method' => 'reschedule', 'uuid' => $appointment->uuid, 'data' => []],

            // 403 errors
            ['method' => 'cancel', 'uuid' => $appointment->uuid, 'data' => ['reason' => 'test'], 'user' => 'other'],
        ];

        foreach ($errorScenarios as $scenario) {
            $user = isset($scenario['user']) && $scenario['user'] === 'other'
                ? $this->otherCustomerUser
                : $this->customerUser;

            $response = $this->actingAs($user)
                ->patchJson("/api/v1/appointments/{$scenario['uuid']}/{$scenario['method']}", $scenario['data']);

            $json = $response->json();

            $this->assertArrayHasKey('type', $json);
            $this->assertStringStartsWith(config('app.url') . '/errors/', $json['type']);
            $this->assertMatchesRegularExpression(
                '/^' . preg_quote(config('app.url'), '/') . '\/errors\/[a-z0-9\-]+$/',
                $json['type'],
                'Type URI must follow pattern: ' . config('app.url') . '/errors/{error-type}'
            );
        }
    }

    public function test_all_error_responses_have_status_matching_http_code(): void
    {
        $appointment = $this->bookAppointment('confirmed');
        $fakeUuid = (string) Str::uuid();

        $errorScenarios = [
            ['method' => 'cancel', 'uuid' => $fakeUuid, 'data' => ['reason' => 'test'], 'expectedStatus' => 404],
            ['method' => 'cancel', 'uuid' => $appointment->uuid, 'data' => [], 'expectedStatus' => 422],
            ['method' => 'cancel', 'uuid' => $appointment->uuid, 'data' => ['reason' => 'test'], 'user' => 'other', 'expectedStatus' => 403],
        ];

        foreach ($errorScenarios as $scenario) {
            $user = isset($scenario['user']) && $scenario['user'] === 'other'
                ? $this->otherCustomerUser
                : $this->customerUser;

            $response = $this->actingAs($user)
                ->patchJson("/api/v1/appointments/{$scenario['uuid']}/{$scenario['method']}", $scenario['data']);

            $response->assertStatus($scenario['expectedStatus']);

            $json = $response->json();
            $this->assertEquals(
                $scenario['expectedStatus'],
                $json['status'],
                "Response status field must match HTTP status code {$scenario['expectedStatus']}"
            );
        }
    }

    public function test_validation_errors_include_errors_field_with_field_map(): void
    {
        $appointment = $this->bookAppointment('confirmed');

        $validationScenarios = [
            ['method' => 'cancel', 'data' => [], 'expectedFields' => ['reason']],
            ['method' => 'reschedule', 'data' => [], 'expectedFields' => ['technician_uuid', 'service_bay_uuid', 'scheduled_start_at']],
            ['method' => 'reschedule', 'data' => ['technician_uuid' => $this->technician->uuid], 'expectedFields' => ['service_bay_uuid', 'scheduled_start_at']],
        ];

        foreach ($validationScenarios as $scenario) {
            $response = $this->actingAs($this->customerUser)
                ->patchJson("/api/v1/appointments/{$appointment->uuid}/{$scenario['method']}", $scenario['data']);

            $response->assertStatus(422);

            $json = $response->json();

            $this->assertArrayHasKey('errors', $json, 'Validation errors must include errors field');
            $this->assertIsArray($json['errors']);

            foreach ($scenario['expectedFields'] as $field) {
                $this->assertArrayHasKey($field, $json['errors'], "Errors map must include field: {$field}");
                $this->assertIsArray($json['errors'][$field]);
                $this->assertNotEmpty($json['errors'][$field]);
            }
        }
    }
}
