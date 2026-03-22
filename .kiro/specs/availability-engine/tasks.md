# Implementation Plan: Availability Engine (Epic 5)

## Overview

Implement the Availability Engine API endpoints with FormRequest validation, API Resources, and comprehensive testing. The core AvailabilityService is already complete with all business logic, caching, and overlap detection implemented. This plan focuses on completing the HTTP layer (FormRequests, Resources, Controller methods) and adding comprehensive test coverage.

## Tasks

- [x]   1. Create FormRequest validators for availability endpoints
    - [x] 1.1 Create GetSlotsRequest with validation rules
        - Implement validation: dealership_uuid (required, uuid, exists), service_type_uuid (required, uuid, exists), date (required, date, after_or_equal:today)
        - Add authorize() method returning true (public endpoint)
        - _Requirements: Story 5.4_

    - [x] 1.2 Create GetTechniciansRequest with validation rules
        - Implement validation: dealership_uuid (required, uuid, exists), service_type_uuid (required, uuid, exists), start_at (required, date, after_or_equal:now), end_at (required, date, after:start_at)
        - Add authorize() method returning true (public endpoint)
        - _Requirements: Story 5.3_

    - [x] 1.3 Create GetServiceBaysRequest with validation rules
        - Implement validation: dealership_uuid (required, uuid, exists), start_at (required, date, after_or_equal:now), end_at (required, date, after:start_at)
        - Add authorize() method returning true (public endpoint)
        - _Requirements: Story 5.2_

- [x]   2. Create API Resources for availability responses
    - [x] 2.1 Create AvailabilitySlotResource
        - Transform slot array to JSON with fields: slot_start, slot_end, available_technicians_count, available_bays_count
        - Use JsonResource base class
        - _Requirements: Story 5.4_

    - [x] 2.2 Create TechnicianAvailabilityResource
        - Transform Technician model to JSON with fields: uuid, full_name, specializations (array of names)
        - Load specializations relationship
        - _Requirements: Story 5.3_

    - [x] 2.3 Create ServiceBayAvailabilityResource
        - Transform ServiceBay model to JSON with fields: uuid, name, bay_type
        - Use JsonResource base class
        - _Requirements: Story 5.2_

- [x]   3. Update AvailabilityController with proper implementation
    - [x] 3.1 Add constructor with AvailabilityService dependency injection
        - Inject AvailabilityService via constructor
        - Store as private readonly property
        - _Requirements: Story 5.1, 5.2, 5.3, 5.4_

    - [x] 3.2 Implement slots() method
        - Replace mock implementation with GetSlotsRequest validation
        - Call availabilityService->getSlots() with validated parameters
        - Return JsonResponse with data array and meta object (dealership_uuid, service_type_uuid, date, cached: true, ttl_seconds: 60)
        - Handle ModelNotFoundException and return 404 with RFC 7807 format
        - _Requirements: Story 5.4_

    - [x] 3.3 Implement technicians() method
        - Replace mock implementation with GetTechniciansRequest validation
        - Call availabilityService->getAvailableTechnicians() with validated parameters
        - Return TechnicianAvailabilityResource::collection() with meta object
        - Handle ModelNotFoundException and return 404 with RFC 7807 format
        - _Requirements: Story 5.3_

    - [x] 3.4 Implement serviceBays() method
        - Replace mock implementation with GetServiceBaysRequest validation
        - Call availabilityService->getAvailableBays() with validated parameters
        - Return ServiceBayAvailabilityResource::collection() with meta object
        - Handle ModelNotFoundException and return 404 with RFC 7807 format
        - _Requirements: Story 5.2_

- [x]   4. Checkpoint - Verify API endpoints work correctly
    - Manually test all three endpoints with valid and invalid inputs
    - Verify FormRequest validation returns 422 for invalid data
    - Verify Resources transform data correctly
    - Ensure all tests pass, ask the user if questions arise.

- [ ]\* 5. Write unit tests for overlap detection logic
    - [ ]\* 5.1 Test overlaps() method with various scenarios
        - Test exact same time window overlap
        - Test partial overlap at start
        - Test partial overlap at end
        - Test complete containment
        - Test back-to-back appointments (should NOT overlap)
        - Test non-overlapping intervals
        - _Requirements: Story 5.1_

    - [ ]\* 5.2 Test isBayFree() method
        - Test returns true when no conflicts exist
        - Test returns false when pending appointment overlaps
        - Test returns false when confirmed appointment overlaps
        - Test returns false when in_progress appointment overlaps
        - Test returns true when cancelled appointment exists
        - Test returns true when completed appointment exists
        - Test returns true for back-to-back appointments
        - _Requirements: Story 5.1_

    - [ ]\* 5.3 Test isTechnicianFree() method
        - Test returns true when no conflicts exist
        - Test returns false when appointment overlaps
        - Test handles all appointment statuses correctly
        - _Requirements: Story 5.1_

- [ ]\* 6. Write unit tests for resource availability queries
    - [ ]\* 6.1 Test getAvailableBays() method
        - Test only returns active bays
        - Test filters by dealership UUID
        - Test excludes bays with conflicting appointments
        - Test includes bays with non-conflicting appointments
        - Test handles empty results
        - _Requirements: Story 5.2_

    - [ ]\* 6.2 Test getAvailableTechnicians() method
        - Test only returns active technicians
        - Test filters by dealership UUID
        - Test only returns qualified technicians (with specialization)
        - Test excludes technicians without specialization
        - Test excludes technicians with conflicting appointments
        - Test includes technicians with non-conflicting appointments
        - _Requirements: Story 5.3_

- [ ]\* 7. Write unit tests for slot generation algorithm
    - [ ]\* 7.1 Test computeSlots() with various service durations
        - Test generates correct number of intervals for 60min service
        - Test generates correct number of intervals for 30min service
        - Test generates correct number of intervals for 90min service
        - Test respects 08:00 start time
        - Test respects 18:00 end time
        - Test does not create slots ending after 18:00
        - _Requirements: Story 5.4_

    - [ ]\* 7.2 Test computeSlots() resource filtering
        - Test excludes slots with no available bays
        - Test excludes slots with no available technicians
        - Test includes slots with both resources available
        - Test slot counts match actual available resources
        - _Requirements: Story 5.4_

- [ ]\* 8. Write unit tests for cache behavior
    - [ ]\* 8.1 Test getSlots() caching
        - Test caches result on first call
        - Test returns cached result on second call
        - Test uses correct cache key pattern: slots:{dealership}:{service_type}:{date}
        - Test applies correct cache tags: ['availability', 'dealership:{uuid}']
        - Test respects 60 second TTL
        - _Requirements: Story 5.4_

    - [ ]\* 8.2 Test invalidate() method
        - Test flushes dealership-specific cache
        - Test does not affect other dealerships' cache
        - Test handles cache unavailability gracefully
        - _Requirements: Story 5.4_

- [ ]\* 9. Write feature tests for API endpoints
    - [ ]\* 9.1 Test GET /api/v1/availability/slots endpoint
        - Test returns 200 with valid parameters
        - Test returns 422 with missing dealership_uuid
        - Test returns 422 with invalid date format
        - Test returns 422 with past date
        - Test returns 404 with non-existent dealership_uuid
        - Test returns 404 with non-existent service_type_uuid
        - Test response structure matches schema
        - Test meta object includes correct fields
        - _Requirements: Story 5.4_

    - [ ]\* 9.2 Test GET /api/v1/availability/technicians endpoint
        - Test returns 200 with valid parameters
        - Test returns 422 with missing parameters
        - Test returns 422 when end_at before start_at
        - Test returns 404 with non-existent UUIDs
        - Test response includes technician specializations
        - Test only returns qualified technicians
        - _Requirements: Story 5.3_

    - [ ]\* 9.3 Test GET /api/v1/availability/service-bays endpoint
        - Test returns 200 with valid parameters
        - Test returns 422 with missing parameters
        - Test returns 422 when end_at before start_at
        - Test returns 404 with non-existent dealership_uuid
        - Test response includes bay_type field
        - Test only returns active bays
        - _Requirements: Story 5.2_

- [ ]\* 10. Write integration tests for cache invalidation
    - [ ]\* 10.1 Test cache invalidation on appointment booking
        - Test getSlots() returns different results after booking
        - Test cache is invalidated for correct dealership
        - Test other dealerships' cache not affected
        - _Requirements: Story 5.4_

    - [ ]\* 10.2 Test concurrent availability queries
        - Test multiple concurrent slot queries return consistent results
        - Test cache hit rate improves with repeated queries
        - _Requirements: Story 5.4_

- [ ]\* 11. Write property-based tests for correctness properties
    - [ ]\* 11.1 Property test: Overlap symmetry
        - **Property 1: Overlap Symmetry**
        - **Validates: Requirements Story 5.1**
        - For all valid time intervals A and B: overlaps(A, B) === overlaps(B, A)
        - Generate 100 random time interval pairs and verify symmetry

    - [ ]\* 11.2 Property test: Slot count bounds
        - **Property 2: Slot Count Maximum**
        - **Validates: Requirements Story 5.4**
        - For all service durations D > 0: count(slots) <= floor((600 - D) / 30) + 1
        - Test with durations: 15, 30, 45, 60, 90, 120, 180, 240 minutes

    - [ ]\* 11.3 Property test: Resource availability invariant
        - **Property 3: Positive Resource Counts**
        - **Validates: Requirements Story 5.4**
        - For all returned slots S: S.available_bays_count > 0 AND S.available_technicians_count > 0
        - Verify invariant holds for all slots across multiple test scenarios

- [ ]   12. Final checkpoint - Ensure all tests pass
    - Run full test suite with `make test`
    - Verify all unit, feature, and integration tests pass
    - Check code coverage for AvailabilityService (target: >90%)
    - Ensure all tests pass, ask the user if questions arise.

## Notes

- Tasks marked with `*` are optional and can be skipped for faster MVP
- AvailabilityService is already fully implemented with all business logic
- Focus is on HTTP layer (FormRequests, Resources, Controller) and testing
- All routes are already defined in routes/api.php
- Redis caching is already implemented in AvailabilityService
- Property tests validate universal correctness properties
- Unit tests validate specific examples and edge cases
- Integration tests verify cache invalidation and concurrent access
