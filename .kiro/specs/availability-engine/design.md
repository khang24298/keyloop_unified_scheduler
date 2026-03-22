# Design Document: Availability Engine

## Overview

The Availability Engine is the core scheduling intelligence for the Keyloop Service Scheduler. It provides real-time availability queries for service bays, qualified technicians, and bookable time slots with Redis-backed caching. This engine enforces resource-constrained scheduling by ensuring both a service bay and a qualified technician are available for the full appointment duration before allowing bookings.

The engine implements a cache-aside pattern with tag-based invalidation, 30-minute slot intervals from 08:00–18:00 UTC, and overlap detection using the standard interval algorithm. All queries leverage composite indexes on the appointments table for sub-50ms response times.

## Architecture

```mermaid
graph TB
    Client[API Client]
    Controller[AvailabilityController]
    Service[AvailabilityService]
    Cache[(Redis Cache<br/>LRU 512MB)]
    DB[(MySQL 8.0)]

    Client -->|GET /api/v1/availability/slots| Controller
    Client -->|GET /api/v1/availability/technicians| Controller
    Client -->|GET /api/v1/availability/service-bays| Controller

    Controller -->|getSlots| Service
    Controller -->|getAvailableTechnicians| Service
    Controller -->|getAvailableBays| Service

    Service -->|Check cache| Cache
    Cache -->|Cache miss| Service
    Service -->|Query with indexes| DB
    Service -->|Store result TTL=60s| Cache

    Service -->|Tag: dealership:uuid| Cache
    Service -->|invalidate on booking| Cache
```

````

## Main Algorithm/Workflow

```mermaid
sequenceDiagram
    participant Client
    participant Controller
    participant Service
    participant Cache
    participant DB

    Client->>Controller: GET /slots?dealership_uuid=&service_type_uuid=&date=
    Controller->>Service: getSlots(dealershipUuid, serviceTypeUuid, date)
    Service->>Cache: tags(['availability', 'dealership:uuid'])->get(key)

    alt Cache Hit
        Cache-->>Service: Return cached slots array
        Service-->>Controller: slots[]
    else Cache Miss
        Service->>DB: ServiceType::where('uuid', serviceTypeUuid)->first()
        DB-->>Service: ServiceType with estimated_duration_minutes
        Service->>Service: computeSlots(dealershipUuid, serviceTypeUuid, date)

        loop For each 30-min interval 08:00-18:00
            Service->>DB: getAvailableBays(dealershipUuid, start, end)
            DB-->>Service: Collection of free bays
            Service->>DB: getAvailableTechnicians(dealershipUuid, serviceTypeUuid, start, end)
            DB-->>Service: Collection of qualified free techs

            alt Both resources available
                Service->>Service: Add slot to result array
            end
        end

        Service->>Cache: tags()->put(key, slots, TTL=60s)
        Service-->>Controller: slots[]
    end

    Controller-->>Client: JSON response with slots
````

````

## Components and Interfaces

### Component 1: AvailabilityController

**Purpose**: Thin API controller that validates requests and delegates to AvailabilityService

**Interface**:
```php
class AvailabilityController extends Controller
{
    public function __construct(private AvailabilityService $availabilityService) {}

    public function slots(GetSlotsRequest $request): JsonResponse;
    public function technicians(GetTechniciansRequest $request): JsonResponse;
    public function serviceBays(GetServiceBaysRequest $request): JsonResponse;
}
````

**Responsibilities**:

- Validate incoming requests via FormRequest classes
- Delegate to AvailabilityService methods
- Transform service responses using API Resources
- Return JSON responses with appropriate HTTP status codes

### Component 2: AvailabilityService

**Purpose**: Core business logic for availability queries, caching, and overlap detection

**Interface**:

```php
class AvailabilityService
{
    // Slot generation with caching
    public function getSlots(string $dealershipUuid, string $serviceTypeUuid, string $date): array;

    // Resource availability queries
    public function getAvailableBays(string $dealershipUuid, Carbon $start, Carbon $end): Collection;
    public function getAvailableTechnicians(string $dealershipUuid, string $serviceTypeUuid, Carbon $start, Carbon $end): Collection;

    // Atomic availability checks (used by AppointmentService)
    public function isBayFree(string $bayUuid, Carbon $start, Carbon $end): bool;
    public function isTechnicianFree(string $technicianUuid, Carbon $start, Carbon $end): bool;

    // Cache management
    public function invalidate(string $dealershipUuid): void;

    // Private helpers
    private function overlaps(Builder $query, Carbon $start, Carbon $end): Builder;
    private function computeSlots(string $dealershipUuid, string $serviceTypeUuid, string $date): array;
}
```

**Responsibilities**:

- Generate available time slots for a given date and service type
- Query available service bays and qualified technicians for time windows
- Implement overlap detection algorithm
- Manage Redis cache with tag-based invalidation
- Provide atomic availability checks for booking transactions

### Component 3: Form Request Validators

**Purpose**: Validate and authorize API requests before reaching the controller

**GetSlotsRequest**:

```php
class GetSlotsRequest extends FormRequest
{
    public function authorize(): bool;

    public function rules(): array
    {
        return [
            'dealership_uuid' => 'required|uuid|exists:dealerships,uuid',
            'service_type_uuid' => 'required|uuid|exists:service_types,uuid',
            'date' => 'required|date|after_or_equal:today',
        ];
    }
}
```

**GetTechniciansRequest**:

```php
class GetTechniciansRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'dealership_uuid' => 'required|uuid|exists:dealerships,uuid',
            'service_type_uuid' => 'required|uuid|exists:service_types,uuid',
            'start_at' => 'required|date|after_or_equal:now',
            'end_at' => 'required|date|after:start_at',
        ];
    }
}
```

**GetServiceBaysRequest**:

```php
class GetServiceBaysRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'dealership_uuid' => 'required|uuid|exists:dealerships,uuid',
            'start_at' => 'required|date|after_or_equal:now',
            'end_at' => 'required|date|after:start_at',
        ];
    }
}
```

### Component 4: API Resources

**Purpose**: Transform Eloquent models into consistent JSON responses

**AvailabilitySlotResource**:

```php
class AvailabilitySlotResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'slot_start' => $this['slot_start'],
            'slot_end' => $this['slot_end'],
            'available_technicians_count' => $this['available_technicians_count'],
            'available_bays_count' => $this['available_bays_count'],
        ];
    }
}
```

**TechnicianAvailabilityResource**:

```php
class TechnicianAvailabilityResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'full_name' => $this->full_name,
            'specializations' => $this->specializations->pluck('name'),
        ];
    }
}
```

**ServiceBayAvailabilityResource**:

```php
class ServiceBayAvailabilityResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'name' => $this->name,
            'bay_type' => $this->bay_type,
        ];
    }
}
```

## Data Models

### Model 1: Appointment (Existing)

```php
class Appointment extends Model
{
    protected $fillable = [
        'customer_id', 'vehicle_id', 'dealership_id', 'service_type_id',
        'technician_id', 'service_bay_id', 'scheduled_start_at',
        'scheduled_end_at', 'status', 'notes'
    ];

    protected $casts = [
        'status' => AppointmentStatus::class,
        'scheduled_start_at' => 'datetime',
        'scheduled_end_at' => 'datetime',
    ];
}
```

**Validation Rules**:

- `scheduled_start_at` must be in the future
- `scheduled_end_at` must be after `scheduled_start_at`
- `status` must be one of: pending, confirmed, in_progress, completed, cancelled
- Only pending, confirmed, in_progress appointments block availability

**Indexes Used by Availability Engine**:

```sql
INDEX idx_bay_window (service_bay_id, scheduled_start_at, scheduled_end_at)
INDEX idx_tech_window (technician_id, scheduled_start_at, scheduled_end_at)
INDEX idx_dealer_date (dealership_id, scheduled_start_at, status)
```

### Model 2: ServiceBay (Existing)

```php
class ServiceBay extends Model
{
    protected $fillable = ['uuid', 'dealership_id', 'name', 'bay_type', 'status'];

    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }
}
```

**Validation Rules**:

- `status` must be one of: active, maintenance, inactive
- Only `active` bays are returned in availability queries
- `bay_type` is informational only (no validation enforced)

### Model 3: Technician (Existing)

```php
class Technician extends Model
{
    protected $fillable = ['uuid', 'dealership_id', 'first_name', 'last_name', 'email', 'status'];

    public function specializations(): BelongsToMany
    {
        return $this->belongsToMany(ServiceType::class, 'technician_specializations');
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    public function isQualifiedFor(int $serviceTypeId): bool
    {
        return $this->specializations()->where('service_type_id', $serviceTypeId)->exists();
    }
}
```

**Validation Rules**:

- `status` must be one of: active, on_leave, inactive
- Only `active` technicians are returned in availability queries
- Technician must have entry in `technician_specializations` for the requested service type

### Model 4: ServiceType (Existing)

```php
class ServiceType extends Model
{
    protected $fillable = ['uuid', 'name', 'description', 'estimated_duration_minutes'];

    protected $casts = [
        'estimated_duration_minutes' => 'integer',
    ];
}
```

**Validation Rules**:

- `estimated_duration_minutes` must be positive integer
- Used to calculate `scheduled_end_at` from `scheduled_start_at`
- Determines how many slots fit in the 08:00-18:00 window

## Key Functions with Formal Specifications

### Function 1: getSlots()

```php
public function getSlots(string $dealershipUuid, string $serviceTypeUuid, string $date): array
```

**Preconditions:**

- `$dealershipUuid` is a valid UUID string matching an existing dealership
- `$serviceTypeUuid` is a valid UUID string matching an existing service type
- `$date` is a valid date string in Y-m-d format
- `$date` is today or in the future

**Postconditions:**

- Returns array of slot objects, each containing: slot_start, slot_end, available_technicians_count, available_bays_count
- All slot_start times are at 30-minute intervals starting from 08:00 UTC
- All slot_end times equal slot_start + service type duration
- Only slots where both available_technicians_count > 0 AND available_bays_count > 0 are included
- Result is cached in Redis with TTL of 60 seconds
- Cache key follows pattern: `slots:{dealershipUuid}:{serviceTypeUuid}:{date}`
- Cache is tagged with: `['availability', 'dealership:{dealershipUuid}']`

**Loop Invariants:**

- For each 30-minute interval from 08:00 to 18:00 where slot_end <= 18:00
- All previously computed slots have valid start/end times
- All previously computed slots have non-zero resource counts

### Function 2: getAvailableBays()

```php
public function getAvailableBays(string $dealershipUuid, Carbon $start, Carbon $end): Collection
```

**Preconditions:**

- `$dealershipUuid` is a valid UUID string
- `$start` is a Carbon datetime instance
- `$end` is a Carbon datetime instance
- `$end` is after `$start`

**Postconditions:**

- Returns Collection of ServiceBay models
- All returned bays have `status = 'active'`
- All returned bays belong to the specified dealership
- No returned bay has a conflicting appointment in the [$start, $end) window
- Conflicting appointments are those with status in ['pending', 'confirmed', 'in_progress']
- Query uses idx_bay_window composite index for performance

### Function 3: getAvailableTechnicians()

```php
public function getAvailableTechnicians(string $dealershipUuid, string $serviceTypeUuid, Carbon $start, Carbon $end): Collection
```

**Preconditions:**

- `$dealershipUuid` is a valid UUID string
- `$serviceTypeUuid` is a valid UUID string
- `$start` is a Carbon datetime instance
- `$end` is a Carbon datetime instance
- `$end` is after `$start`

**Postconditions:**

- Returns Collection of Technician models
- All returned technicians have `status = 'active'`
- All returned technicians belong to the specified dealership
- All returned technicians have a specialization matching the service type (via technician_specializations table)
- No returned technician has a conflicting appointment in the [$start, $end) window
- Conflicting appointments are those with status in ['pending', 'confirmed', 'in_progress']
- Query uses idx_tech_window composite index for performance

### Function 4: isBayFree()

```php
public function isBayFree(string $bayUuid, Carbon $start, Carbon $end): bool
```

**Preconditions:**

- `$bayUuid` is a valid UUID string
- `$start` is a Carbon datetime instance
- `$end` is a Carbon datetime instance
- `$end` is after `$start`

**Postconditions:**

- Returns `true` if and only if no conflicting appointments exist for the bay
- Returns `false` if any appointment with status in ['pending', 'confirmed', 'in_progress'] overlaps the window
- Uses overlap detection algorithm: `existing.start < new.end AND existing.end > new.start`
- Back-to-back appointments are allowed (existing.end == new.start does NOT conflict)
- Query uses idx_bay_window composite index

### Function 5: isTechnicianFree()

```php
public function isTechnicianFree(string $technicianUuid, Carbon $start, Carbon $end): bool
```

**Preconditions:**

- `$technicianUuid` is a valid UUID string
- `$start` is a Carbon datetime instance
- `$end` is a Carbon datetime instance
- `$end` is after `$start`

**Postconditions:**

- Returns `true` if and only if no conflicting appointments exist for the technician
- Returns `false` if any appointment with status in ['pending', 'confirmed', 'in_progress'] overlaps the window
- Uses overlap detection algorithm: `existing.start < new.end AND existing.end > new.start`
- Back-to-back appointments are allowed (existing.end == new.start does NOT conflict)
- Query uses idx_tech_window composite index

### Function 6: invalidate()

```php
public function invalidate(string $dealershipUuid): void
```

**Preconditions:**

- `$dealershipUuid` is a valid UUID string

**Postconditions:**

- All cache entries tagged with `dealership:{dealershipUuid}` are flushed from Redis
- This includes all slot cache entries for that dealership across all service types and dates
- No return value (void)
- Called after any appointment mutation (create, update, cancel, reschedule)

**Loop Invariants:** N/A (no loops)

## Algorithmic Pseudocode

### Main Processing Algorithm: computeSlots()

```php
ALGORITHM computeSlots(dealershipUuid, serviceTypeUuid, date)
INPUT: dealershipUuid (string), serviceTypeUuid (string), date (string Y-m-d)
OUTPUT: slots (array of slot objects)

BEGIN
  // Step 1: Fetch service type to get duration
  serviceType ← ServiceType::where('uuid', serviceTypeUuid)->firstOrFail()
  duration ← serviceType.estimated_duration_minutes

  ASSERT duration > 0

  // Step 2: Initialize time window
  cursor ← Carbon::parse(date + " 08:00:00", "UTC")
  dayEnd ← Carbon::parse(date + " 18:00:00", "UTC")
  slots ← []

  // Step 3: Generate slots at 30-minute intervals
  WHILE cursor.copy().addMinutes(duration) <= dayEnd DO
    ASSERT cursor < dayEnd

    slotEnd ← cursor.copy().addMinutes(duration)

    // Step 4: Query available resources for this slot
    availableBays ← getAvailableBays(dealershipUuid, cursor, slotEnd)
    availableTechnicians ← getAvailableTechnicians(dealershipUuid, serviceTypeUuid, cursor, slotEnd)

    // Step 5: Only include slot if both resources available
    IF availableBays.isNotEmpty() AND availableTechnicians.isNotEmpty() THEN
      slot ← {
        slot_start: cursor.toIso8601String(),
        slot_end: slotEnd.toIso8601String(),
        available_technicians_count: availableTechnicians.count(),
        available_bays_count: availableBays.count()
      }
      slots.append(slot)
    END IF

    // Step 6: Move to next interval
    cursor.addMinutes(30)
  END WHILE

  ASSERT all slots have valid start/end times
  ASSERT all slots have positive resource counts

  RETURN slots
END
```

**Preconditions:**

- serviceTypeUuid exists in database
- date is valid Y-m-d format
- dealershipUuid exists in database

**Postconditions:**

- Returns array of slot objects
- Each slot has both bays and technicians available
- Slots are at 30-minute intervals
- All slot end times are <= 18:00 UTC

**Loop Invariants:**

- cursor is always < dayEnd when loop continues
- All previously added slots have non-empty resource collections
- cursor advances by exactly 30 minutes each iteration

### Overlap Detection Algorithm

```php
ALGORITHM overlaps(query, start, end)
INPUT: query (Eloquent Builder), start (Carbon), end (Carbon)
OUTPUT: query (modified Builder with overlap conditions)

BEGIN
  // Standard interval overlap algorithm
  // Two intervals [a1, a2) and [b1, b2) overlap if:
  // a1 < b2 AND a2 > b1

  ASSERT start < end

  query ← query.where('scheduled_start_at', '<', end)
  query ← query.where('scheduled_end_at', '>', start)
  query ← query.whereIn('status', ['pending', 'confirmed', 'in_progress'])

  RETURN query
END
```

**Preconditions:**

- query is a valid Eloquent Builder instance on appointments table
- start < end

**Postconditions:**

- Returns Builder with WHERE clauses for overlap detection
- Only considers non-terminal appointment statuses
- Back-to-back appointments (end == start) do NOT overlap

**Edge Cases:**

- Appointment ending at 10:00 does NOT block appointment starting at 10:00
- Appointment starting at 09:00 DOES block appointment ending at 09:01
- Cancelled and completed appointments are ignored

### Available Bays Query Algorithm

```php
ALGORITHM getAvailableBays(dealershipUuid, start, end)
INPUT: dealershipUuid (string), start (Carbon), end (Carbon)
OUTPUT: bays (Collection of ServiceBay models)

BEGIN
  ASSERT start < end

  // Step 1: Find dealership by UUID
  dealership ← Dealership::where('uuid', dealershipUuid)->firstOrFail()

  // Step 2: Query active bays without conflicting appointments
  bays ← ServiceBay::where('status', 'active')
    .where('dealership_id', dealership.id)
    .whereDoesntHave('appointments', FUNCTION(query) {
      overlaps(query, start, end)
    })
    .get()

  ASSERT all bays have status = 'active'
  ASSERT all bays belong to dealership

  RETURN bays
END
```

**Preconditions:**

- dealershipUuid exists in database
- start < end

**Postconditions:**

- Returns Collection of ServiceBay models
- All bays have status = 'active'
- No bay has overlapping appointment in [start, end) window
- Query uses idx_bay_window composite index

**Loop Invariants:** N/A (single query execution)

### Available Technicians Query Algorithm

```php
ALGORITHM getAvailableTechnicians(dealershipUuid, serviceTypeUuid, start, end)
INPUT: dealershipUuid (string), serviceTypeUuid (string), start (Carbon), end (Carbon)
OUTPUT: technicians (Collection of Technician models)

BEGIN
  ASSERT start < end

  // Step 1: Find dealership and service type by UUID
  dealership ← Dealership::where('uuid', dealershipUuid)->firstOrFail()
  serviceType ← ServiceType::where('uuid', serviceTypeUuid)->firstOrFail()

  // Step 2: Query active, qualified technicians without conflicts
  technicians ← Technician::where('status', 'active')
    .where('dealership_id', dealership.id)
    .whereHas('specializations', FUNCTION(query) USE (serviceType) {
      query.where('service_type_id', serviceType.id)
    })
    .whereDoesntHave('appointments', FUNCTION(query) USE (start, end) {
      overlaps(query, start, end)
    })
    .get()

  ASSERT all technicians have status = 'active'
  ASSERT all technicians belong to dealership
  ASSERT all technicians have specialization for service type

  RETURN technicians
END
```

**Preconditions:**

- dealershipUuid exists in database
- serviceTypeUuid exists in database
- start < end

**Postconditions:**

- Returns Collection of Technician models
- All technicians have status = 'active'
- All technicians have entry in technician_specializations for the service type
- No technician has overlapping appointment in [start, end) window
- Query uses idx_tech_window composite index

**Loop Invariants:** N/A (single query execution)

## Example Usage

```php
// Example 1: Get available slots for a date
$availabilityService = app(AvailabilityService::class);

$slots = $availabilityService->getSlots(
    dealershipUuid: 'f47ac10b-58cc-4372-a567-0e02b2c3d479',
    serviceTypeUuid: 'a1b2c3d4-e5f6-7890-abcd-ef1234567890',
    date: '2025-06-15'
);

// Result: Array of slot objects
// [
//   {
//     "slot_start": "2025-06-15T08:00:00Z",
//     "slot_end": "2025-06-15T09:00:00Z",
//     "available_technicians_count": 3,
//     "available_bays_count": 5
//   },
//   ...
// ]
```

```php
// Example 2: Check if specific bay is free
$start = Carbon::parse('2025-06-15 09:00:00', 'UTC');
$end = Carbon::parse('2025-06-15 10:00:00', 'UTC');

$isFree = $availabilityService->isBayFree(
    bayUuid: 'b1a2c3d4-e5f6-7890-abcd-ef1234567890',
    start: $start,
    end: $end
);

if ($isFree) {
    // Bay is available for booking
} else {
    // Bay has conflicting appointment
}
```

```php
// Example 3: Get available technicians for a window
$technicians = $availabilityService->getAvailableTechnicians(
    dealershipUuid: 'f47ac10b-58cc-4372-a567-0e02b2c3d479',
    serviceTypeUuid: 'a1b2c3d4-e5f6-7890-abcd-ef1234567890',
    start: Carbon::parse('2025-06-15 14:00:00', 'UTC'),
    end: Carbon::parse('2025-06-15 15:00:00', 'UTC')
);

// Result: Collection of Technician models
// Each technician is active, qualified, and free for the window
```

```php
// Example 4: Cache invalidation after booking
$appointmentService->book($appointmentData);

// Invalidate availability cache for the dealership
$availabilityService->invalidate($dealershipUuid);

// Next getSlots() call will recompute from database
```

```php
// Example 5: Controller usage
class AvailabilityController extends Controller
{
    public function __construct(private AvailabilityService $availabilityService) {}

    public function slots(GetSlotsRequest $request): JsonResponse
    {
        $slots = $this->availabilityService->getSlots(
            $request->validated('dealership_uuid'),
            $request->validated('service_type_uuid'),
            $request->validated('date')
        );

        return response()->json([
            'data' => $slots,
            'meta' => [
                'dealership_uuid' => $request->validated('dealership_uuid'),
                'service_type_uuid' => $request->validated('service_type_uuid'),
                'date' => $request->validated('date'),
                'cached' => true,
                'ttl_seconds' => 60
            ]
        ]);
    }
}
```

## Database Query Patterns with Index Usage

### Query 1: Find Overlapping Appointments for Bay

```sql
-- Used by: isBayFree(), getAvailableBays()
-- Index used: idx_bay_window (service_bay_id, scheduled_start_at, scheduled_end_at)

SELECT COUNT(*)
FROM appointments
WHERE service_bay_id = ?
  AND scheduled_start_at < ?  -- new_end
  AND scheduled_end_at > ?    -- new_start
  AND status IN ('pending', 'confirmed', 'in_progress')
  AND deleted_at IS NULL;

-- EXPLAIN output:
-- type: ref
-- key: idx_bay_window
-- rows: ~1-10 (highly selective)
```

### Query 2: Find Overlapping Appointments for Technician

```sql
-- Used by: isTechnicianFree(), getAvailableTechnicians()
-- Index used: idx_tech_window (technician_id, scheduled_start_at, scheduled_end_at)

SELECT COUNT(*)
FROM appointments
WHERE technician_id = ?
  AND scheduled_start_at < ?  -- new_end
  AND scheduled_end_at > ?    -- new_start
  AND status IN ('pending', 'confirmed', 'in_progress')
  AND deleted_at IS NULL;

-- EXPLAIN output:
-- type: ref
-- key: idx_tech_window
-- rows: ~1-10 (highly selective)
```

### Query 3: Get Active Service Bays Without Conflicts

```sql
-- Used by: getAvailableBays()
-- Indexes used:
--   - (dealership_id, status) on service_bays
--   - idx_bay_window on appointments

SELECT sb.*
FROM service_bays sb
WHERE sb.dealership_id = ?
  AND sb.status = 'active'
  AND NOT EXISTS (
    SELECT 1
    FROM appointments a
    WHERE a.service_bay_id = sb.id
      AND a.scheduled_start_at < ?  -- slot_end
      AND a.scheduled_end_at > ?    -- slot_start
      AND a.status IN ('pending', 'confirmed', 'in_progress')
      AND a.deleted_at IS NULL
  );

-- EXPLAIN output:
-- service_bays: type=ref, key=(dealership_id, status)
-- appointments: type=ref, key=idx_bay_window
```

### Query 4: Get Active Qualified Technicians Without Conflicts

```sql
-- Used by: getAvailableTechnicians()
-- Indexes used:
--   - (dealership_id, status) on technicians
--   - (technician_id, service_type_id) on technician_specializations
--   - idx_tech_window on appointments

SELECT t.*
FROM technicians t
INNER JOIN technician_specializations ts ON t.id = ts.technician_id
WHERE t.dealership_id = ?
  AND t.status = 'active'
  AND ts.service_type_id = ?
  AND NOT EXISTS (
    SELECT 1
    FROM appointments a
    WHERE a.technician_id = t.id
      AND a.scheduled_start_at < ?  -- slot_end
      AND a.scheduled_end_at > ?    -- slot_start
      AND a.status IN ('pending', 'confirmed', 'in_progress')
      AND a.deleted_at IS NULL
  );

-- EXPLAIN output:
-- technicians: type=ref, key=(dealership_id, status)
-- technician_specializations: type=ref, key=(technician_id, service_type_id)
-- appointments: type=ref, key=idx_tech_window
```

## Cache Implementation Details

### Cache Architecture

```mermaid
graph LR
    Service[AvailabilityService]
    Redis[(Redis 7.x<br/>LRU 512MB)]
    MySQL[(MySQL 8.0)]

    Service -->|1. Check cache| Redis
    Redis -->|Hit: return| Service
    Redis -->|Miss| Service
    Service -->|2. Query DB| MySQL
    MySQL -->|Result| Service
    Service -->|3. Store TTL=60s| Redis

    Service -->|On booking| Redis
    Redis -->|Flush tags| Redis
```

### Cache Key Strategy

**Pattern**: `slots:{dealershipUuid}:{serviceTypeUuid}:{date}`

**Examples**:

```
slots:f47ac10b-58cc-4372-a567-0e02b2c3d479:a1b2c3d4-e5f6-7890-abcd-ef1234567890:2025-06-15
slots:f47ac10b-58cc-4372-a567-0e02b2c3d479:b2c3d4e5-f6a7-8901-bcde-f12345678901:2025-06-15
slots:f47ac10b-58cc-4372-a567-0e02b2c3d479:a1b2c3d4-e5f6-7890-abcd-ef1234567890:2025-06-16
```

### Cache Tags

**Tags Applied**:

- `availability` - Global tag for all availability cache entries
- `dealership:{uuid}` - Dealership-specific tag for targeted invalidation

**Tag Usage**:

```php
Cache::tags(['availability', 'dealership:f47ac10b-58cc-4372-a567-0e02b2c3d479'])
    ->remember($cacheKey, 60, function() {
        return $this->computeSlots(...);
    });
```

### Cache TTL Configuration

```php
class AvailabilityService
{
    private const SLOT_CACHE_TTL = 60;      // 60 seconds for slot queries
    private const RESOURCE_CACHE_TTL = 30;  // 30 seconds for resource lists (future use)
    private const SLOT_INTERVAL_MINS = 30;  // 30-minute slot intervals
}
```

**Rationale**:

- 60-second TTL balances freshness with performance
- Short TTL acceptable because cache rebuilds are fast (<100ms)
- Tag-based invalidation ensures immediate consistency on bookings

### Cache Invalidation Triggers

**When to Invalidate**:

1. Appointment created → `invalidate($dealershipUuid)`
2. Appointment updated (rescheduled) → `invalidate($oldDealershipUuid)` + `invalidate($newDealershipUuid)`
3. Appointment cancelled → `invalidate($dealershipUuid)`
4. Appointment status changed → `invalidate($dealershipUuid)`

**Implementation**:

```php
// In AppointmentService::book()
DB::transaction(function() use ($data) {
    $appointment = Appointment::create($data);
    $this->availabilityService->invalidate($appointment->dealership->uuid);
    return $appointment;
});

// In AppointmentService::cancel()
$appointment->update(['status' => AppointmentStatus::CANCELLED]);
$this->availabilityService->invalidate($appointment->dealership->uuid);

// In AppointmentService::reschedule()
$oldDealershipUuid = $appointment->dealership->uuid;
$appointment->update($newData);
$this->availabilityService->invalidate($oldDealershipUuid);
if ($newDealershipUuid !== $oldDealershipUuid) {
    $this->availabilityService->invalidate($newDealershipUuid);
}
```

### Redis Configuration

**From docker-compose.yml**:

```yaml
redis:
    image: redis:7-alpine
    command: redis-server --maxmemory 512mb --maxmemory-policy allkeys-lru
    ports:
        - "6379:6379"
```

**Laravel Cache Config** (config/cache.php):

```php
'redis' => [
    'driver' => 'redis',
    'connection' => env('REDIS_CACHE_CONNECTION', 'cache'),
    'lock_connection' => env('REDIS_CACHE_LOCK_CONNECTION', 'default'),
],
```

**Environment Variables** (.env):

```
CACHE_STORE=redis
REDIS_HOST=redis
REDIS_PASSWORD=null
REDIS_PORT=6379
REDIS_CACHE_CONNECTION=cache
```

## API Request/Response Schemas

### Endpoint 1: GET /api/v1/availability/slots

**Request**:

```http
GET /api/v1/availability/slots?dealership_uuid=f47ac10b-58cc-4372-a567-0e02b2c3d479&service_type_uuid=a1b2c3d4-e5f6-7890-abcd-ef1234567890&date=2025-06-15
Authorization: Bearer {token}
Accept: application/json
```

**Query Parameters**:
| Parameter | Type | Required | Validation | Description |
|-----------|------|----------|------------|-------------|
| dealership_uuid | string | Yes | uuid, exists:dealerships,uuid | Dealership identifier |
| service_type_uuid | string | Yes | uuid, exists:service_types,uuid | Service type identifier |
| date | string | Yes | date (Y-m-d), after_or_equal:today | Date to query slots for |

**Success Response (200 OK)**:

```json
{
    "data": [
        {
            "slot_start": "2025-06-15T08:00:00Z",
            "slot_end": "2025-06-15T09:00:00Z",
            "available_technicians_count": 3,
            "available_bays_count": 5
        },
        {
            "slot_start": "2025-06-15T08:30:00Z",
            "slot_end": "2025-06-15T09:30:00Z",
            "available_technicians_count": 3,
            "available_bays_count": 5
        },
        {
            "slot_start": "2025-06-15T09:00:00Z",
            "slot_end": "2025-06-15T10:00:00Z",
            "available_technicians_count": 2,
            "available_bays_count": 4
        }
    ],
    "meta": {
        "dealership_uuid": "f47ac10b-58cc-4372-a567-0e02b2c3d479",
        "service_type_uuid": "a1b2c3d4-e5f6-7890-abcd-ef1234567890",
        "date": "2025-06-15",
        "cached": true,
        "ttl_seconds": 60
    }
}
```

**Error Response (422 Unprocessable Entity)**:

```json
{
    "type": "https://tools.ietf.org/html/rfc7231#section-6.5.1",
    "title": "Validation Error",
    "status": 422,
    "detail": "The given data was invalid.",
    "errors": {
        "dealership_uuid": ["The dealership uuid field is required."],
        "date": ["The date must be a date after or equal to today."]
    }
}
```

**Error Response (404 Not Found)**:

```json
{
    "type": "https://tools.ietf.org/html/rfc7231#section-6.5.4",
    "title": "Not Found",
    "status": 404,
    "detail": "Service type not found."
}
```

### Endpoint 2: GET /api/v1/availability/technicians

**Request**:

```http
GET /api/v1/availability/technicians?dealership_uuid=f47ac10b-58cc-4372-a567-0e02b2c3d479&service_type_uuid=a1b2c3d4-e5f6-7890-abcd-ef1234567890&start_at=2025-06-15T09:00:00Z&end_at=2025-06-15T10:00:00Z
Authorization: Bearer {token}
Accept: application/json
```

**Query Parameters**:
| Parameter | Type | Required | Validation | Description |
|-----------|------|----------|------------|-------------|
| dealership_uuid | string | Yes | uuid, exists:dealerships,uuid | Dealership identifier |
| service_type_uuid | string | Yes | uuid, exists:service_types,uuid | Service type identifier |
| start_at | string | Yes | date (ISO 8601), after_or_equal:now | Window start time |
| end_at | string | Yes | date (ISO 8601), after:start_at | Window end time |

**Success Response (200 OK)**:

```json
{
    "data": [
        {
            "uuid": "t1a2b3c4-d5e6-7890-abcd-ef1234567890",
            "full_name": "John Smith",
            "specializations": ["Oil Change", "Brake Service", "Tire Rotation"]
        },
        {
            "uuid": "t2b3c4d5-e6f7-8901-bcde-f12345678901",
            "full_name": "Jane Doe",
            "specializations": ["Oil Change", "Engine Diagnostics"]
        }
    ],
    "meta": {
        "dealership_uuid": "f47ac10b-58cc-4372-a567-0e02b2c3d479",
        "service_type_uuid": "a1b2c3d4-e5f6-7890-abcd-ef1234567890",
        "start_at": "2025-06-15T09:00:00Z",
        "end_at": "2025-06-15T10:00:00Z",
        "count": 2
    }
}
```

### Endpoint 3: GET /api/v1/availability/service-bays

**Request**:

```http
GET /api/v1/availability/service-bays?dealership_uuid=f47ac10b-58cc-4372-a567-0e02b2c3d479&start_at=2025-06-15T09:00:00Z&end_at=2025-06-15T10:00:00Z
Authorization: Bearer {token}
Accept: application/json
```

**Query Parameters**:
| Parameter | Type | Required | Validation | Description |
|-----------|------|----------|------------|-------------|
| dealership_uuid | string | Yes | uuid, exists:dealerships,uuid | Dealership identifier |
| start_at | string | Yes | date (ISO 8601), after_or_equal:now | Window start time |
| end_at | string | Yes | date (ISO 8601), after:start_at | Window end time |

**Success Response (200 OK)**:

```json
{
    "data": [
        {
            "uuid": "b1a2c3d4-e5f6-7890-abcd-ef1234567890",
            "name": "Bay 1",
            "bay_type": "general"
        },
        {
            "uuid": "b2c3d4e5-f6a7-8901-bcde-f12345678901",
            "name": "Bay 2",
            "bay_type": "electric"
        },
        {
            "uuid": "b3d4e5f6-a7b8-9012-cdef-123456789012",
            "name": "Bay 3",
            "bay_type": "general"
        }
    ],
    "meta": {
        "dealership_uuid": "f47ac10b-58cc-4372-a567-0e02b2c3d479",
        "start_at": "2025-06-15T09:00:00Z",
        "end_at": "2025-06-15T10:00:00Z",
        "count": 3
    }
}
```

## Error Handling

### Error Scenario 1: Invalid Dealership UUID

**Condition**: Dealership UUID does not exist in database
**Response**: 404 Not Found
**Recovery**: Client should verify dealership UUID or fetch valid dealerships list

```json
{
    "type": "https://tools.ietf.org/html/rfc7231#section-6.5.4",
    "title": "Not Found",
    "status": 404,
    "detail": "Dealership not found with UUID: f47ac10b-58cc-4372-a567-0e02b2c3d479"
}
```

### Error Scenario 2: Invalid Service Type UUID

**Condition**: Service type UUID does not exist in database
**Response**: 404 Not Found
**Recovery**: Client should verify service type UUID or fetch valid service types list

```json
{
    "type": "https://tools.ietf.org/html/rfc7231#section-6.5.4",
    "title": "Not Found",
    "status": 404,
    "detail": "Service type not found with UUID: a1b2c3d4-e5f6-7890-abcd-ef1234567890"
}
```

### Error Scenario 3: Date in the Past

**Condition**: Requested date is before today
**Response**: 422 Unprocessable Entity
**Recovery**: Client should request a date today or in the future

```json
{
    "type": "https://tools.ietf.org/html/rfc7231#section-6.5.1",
    "title": "Validation Error",
    "status": 422,
    "detail": "The given data was invalid.",
    "errors": {
        "date": ["The date must be a date after or equal to today."]
    }
}
```

### Error Scenario 4: End Time Before Start Time

**Condition**: end_at parameter is before or equal to start_at
**Response**: 422 Unprocessable Entity
**Recovery**: Client should ensure end_at > start_at

```json
{
    "type": "https://tools.ietf.org/html/rfc7231#section-6.5.1",
    "title": "Validation Error",
    "status": 422,
    "detail": "The given data was invalid.",
    "errors": {
        "end_at": ["The end at must be a date after start at."]
    }
}
```

### Error Scenario 5: Redis Cache Unavailable

**Condition**: Redis connection fails or times out
**Response**: 200 OK (graceful degradation - query DB directly)
**Recovery**: System automatically falls back to database queries without caching

**Implementation**:

```php
public function getSlots(string $dealershipUuid, string $serviceTypeUuid, string $date): array
{
    try {
        $cacheKey = "slots:{$dealershipUuid}:{$serviceTypeUuid}:{$date}";

        return Cache::tags(['availability', "dealership:{$dealershipUuid}"])
            ->remember($cacheKey, self::SLOT_CACHE_TTL, function () use ($dealershipUuid, $serviceTypeUuid, $date) {
                return $this->computeSlots($dealershipUuid, $serviceTypeUuid, $date);
            });
    } catch (RedisException $e) {
        // Log error and fall back to direct computation
        Log::warning('Redis unavailable, computing slots without cache', [
            'dealership_uuid' => $dealershipUuid,
            'service_type_uuid' => $serviceTypeUuid,
            'date' => $date,
            'error' => $e->getMessage()
        ]);

        return $this->computeSlots($dealershipUuid, $serviceTypeUuid, $date);
    }
}
```

### Error Scenario 6: No Available Slots

**Condition**: All time windows have either no available bays or no available technicians
**Response**: 200 OK with empty data array
**Recovery**: Client should display "No availability" message or suggest alternative dates

```json
{
    "data": [],
    "meta": {
        "dealership_uuid": "f47ac10b-58cc-4372-a567-0e02b2c3d479",
        "service_type_uuid": "a1b2c3d4-e5f6-7890-abcd-ef1234567890",
        "date": "2025-06-15",
        "cached": true,
        "ttl_seconds": 60
    }
}
```

## Testing Strategy

### Unit Testing Approach

**Test Coverage Goals**:

- 100% coverage of AvailabilityService public methods
- 100% coverage of overlap detection logic
- Edge case coverage for boundary conditions

**Key Unit Tests**:

1. **Overlap Detection Tests**:

```php
test('overlaps detects exact same time window')
test('overlaps detects partial overlap at start')
test('overlaps detects partial overlap at end')
test('overlaps detects complete containment')
test('overlaps allows back-to-back appointments')
test('overlaps ignores cancelled appointments')
test('overlaps ignores completed appointments')
test('overlaps considers pending appointments')
test('overlaps considers confirmed appointments')
test('overlaps considers in_progress appointments')
```

2. **Slot Generation Tests**:

```php
test('computeSlots generates correct number of intervals for 60min service')
test('computeSlots generates correct number of intervals for 30min service')
test('computeSlots generates correct number of intervals for 90min service')
test('computeSlots excludes slots with no available bays')
test('computeSlots excludes slots with no available technicians')
test('computeSlots includes slots with both resources available')
test('computeSlots respects 08:00 start time')
test('computeSlots respects 18:00 end time')
test('computeSlots does not create slots ending after 18:00')
```

3. **Bay Availability Tests**:

```php
test('isBayFree returns true when no conflicts exist')
test('isBayFree returns false when pending appointment overlaps')
test('isBayFree returns false when confirmed appointment overlaps')
test('isBayFree returns false when in_progress appointment overlaps')
test('isBayFree returns true when cancelled appointment exists')
test('isBayFree returns true when completed appointment exists')
test('isBayFree returns true for back-to-back appointments')
test('getAvailableBays only returns active bays')
test('getAvailableBays filters by dealership')
```

4. **Technician Availability Tests**:

```php
test('isTechnicianFree returns true when no conflicts exist')
test('isTechnicianFree returns false when appointment overlaps')
test('getAvailableTechnicians only returns active technicians')
test('getAvailableTechnicians only returns qualified technicians')
test('getAvailableTechnicians filters by dealership')
test('getAvailableTechnicians excludes technicians without specialization')
```

5. **Cache Tests**:

```php
test('getSlots caches result on first call')
test('getSlots returns cached result on second call')
test('getSlots uses correct cache key pattern')
test('getSlots applies correct cache tags')
test('getSlots respects 60 second TTL')
test('invalidate flushes dealership-specific cache')
test('invalidate does not affect other dealerships')
```

### Property-Based Testing Approach

**Property Test Library**: PHPUnit with custom generators

**Properties to Test**:

1. **Overlap Symmetry Property**:

```php
// Property: If interval A overlaps B, then B overlaps A
test('overlap detection is symmetric')
{
    // For all valid time intervals A and B:
    // overlaps(A, B) === overlaps(B, A)

    $generator = new TimeIntervalGenerator();

    for ($i = 0; $i < 100; $i++) {
        [$startA, $endA] = $generator->generate();
        [$startB, $endB] = $generator->generate();

        $overlapAB = $this->checkOverlap($startA, $endA, $startB, $endB);
        $overlapBA = $this->checkOverlap($startB, $endB, $startA, $endA);

        $this->assertEquals($overlapAB, $overlapBA);
    }
}
```

2. **Slot Count Property**:

```php
// Property: Number of slots <= (600 minutes / interval) for any service duration
test('slot count never exceeds theoretical maximum')
{
    // For all service durations D where D > 0:
    // count(slots) <= floor((600 - D) / 30) + 1

    $durations = [15, 30, 45, 60, 90, 120, 180, 240];

    foreach ($durations as $duration) {
        $maxSlots = floor((600 - $duration) / 30) + 1;
        $slots = $this->generateSlots($duration);

        $this->assertLessThanOrEqual($maxSlots, count($slots));
    }
}
```

3. **Resource Availability Property**:

```php
// Property: If a slot is returned, both resources must be available
test('all returned slots have positive resource counts')
{
    // For all returned slots S:
    // S.available_bays_count > 0 AND S.available_technicians_count > 0

    $slots = $this->availabilityService->getSlots($dealershipUuid, $serviceTypeUuid, $date);

    foreach ($slots as $slot) {
        $this->assertGreaterThan(0, $slot['available_bays_count']);
        $this->assertGreaterThan(0, $slot['available_technicians_count']);
    }
}
```

### Integration Testing Approach

**Integration Test Scenarios**:

1. **Full Slot Query Flow**:

```php
test('slots endpoint returns cached results on subsequent calls')
{
    // Arrange: Seed database with dealership, service type, bays, technicians
    $dealership = Dealership::factory()->create();
    $serviceType = ServiceType::factory()->create(['estimated_duration_minutes' => 60]);
    ServiceBay::factory()->count(5)->create(['dealership_id' => $dealership->id, 'status' => 'active']);
    Technician::factory()->count(3)->create(['dealership_id' => $dealership->id, 'status' => 'active'])
        ->each(fn($tech) => $tech->specializations()->attach($serviceType->id));

    // Act: Make first request
    $response1 = $this->getJson("/api/v1/availability/slots?dealership_uuid={$dealership->uuid}&service_type_uuid={$serviceType->uuid}&date=2025-06-15");

    // Assert: Query count should be > 0
    $queryCount1 = DB::getQueryLog();

    // Act: Make second request
    $response2 = $this->getJson("/api/v1/availability/slots?dealership_uuid={$dealership->uuid}&service_type_uuid={$serviceType->uuid}&date=2025-06-15");

    // Assert: Query count should be 0 (cached)
    $queryCount2 = DB::getQueryLog();

    $this->assertEquals($response1->json('data'), $response2->json('data'));
    $this->assertLessThan(count($queryCount1), count($queryCount2));
}
```

2. **Cache Invalidation on Booking**:

```php
test('booking appointment invalidates availability cache')
{
    // Arrange: Get initial slots
    $slots1 = $this->getJson("/api/v1/availability/slots?...")->json('data');

    // Act: Book an appointment
    $this->postJson('/api/v1/appointments', $appointmentData);

    // Assert: Next slots query should show reduced availability
    $slots2 = $this->getJson("/api/v1/availability/slots?...")->json('data');

    // At least one slot should have reduced counts or be removed
    $this->assertNotEquals($slots1, $slots2);
}
```

3. **Concurrent Availability Queries**:

```php
test('concurrent slot queries return consistent results')
{
    // Arrange: Seed data
    // Act: Make 10 concurrent requests
    $responses = [];
    for ($i = 0; $i < 10; $i++) {
        $responses[] = $this->getJson("/api/v1/availability/slots?...");
    }

    // Assert: All responses should be identical
    $firstResponse = $responses[0]->json('data');
    foreach ($responses as $response) {
        $this->assertEquals($firstResponse, $response->json('data'));
    }
}
```

## Performance Considerations

### Query Performance Targets

| Query Type                | Target Response Time | Index Used                                | Expected Rows Scanned |
| ------------------------- | -------------------- | ----------------------------------------- | --------------------- |
| isBayFree()               | < 10ms               | idx_bay_window                            | 1-10                  |
| isTechnicianFree()        | < 10ms               | idx_tech_window                           | 1-10                  |
| getAvailableBays()        | < 20ms               | (dealership_id, status) + idx_bay_window  | 10-50                 |
| getAvailableTechnicians() | < 30ms               | (dealership_id, status) + idx_tech_window | 10-50                 |
| computeSlots()            | < 100ms              | All above                                 | 200-500 total         |
| getSlots() (cached)       | < 5ms                | Redis lookup                              | 0 (cache hit)         |

### Optimization Strategies

1. **Composite Index Usage**:
    - `idx_bay_window (service_bay_id, scheduled_start_at, scheduled_end_at)` enables index-only scans for overlap detection
    - `idx_tech_window (technician_id, scheduled_start_at, scheduled_end_at)` same for technician queries
    - Both indexes are covering indexes for the overlap query

2. **Query Batching**:
    - `computeSlots()` makes 2 queries per slot (bays + technicians)
    - For 20 slots, this is 40 queries
    - Each query is fast (<30ms) due to indexes
    - Total time: ~100ms for full day computation

3. **Cache-Aside Pattern**:
    - First request: 100ms (DB queries)
    - Subsequent requests: <5ms (Redis)
    - 95% cache hit rate expected in production
    - Average response time: 0.95 _ 5ms + 0.05 _ 100ms = 9.75ms

4. **Redis Performance**:
    - LRU eviction policy ensures hot data stays in cache
    - 512MB cache size supports ~50,000 slot cache entries
    - Tag-based invalidation is O(n) where n = entries per dealership (~100)
    - Invalidation time: <10ms per dealership

5. **Database Connection Pooling**:
    - Laravel uses persistent connections by default
    - Connection reuse eliminates handshake overhead
    - Typical connection time: <1ms (reused) vs ~50ms (new)

### Scalability Considerations

**Current Capacity** (single server):

- 100 requests/second for cached queries (5ms each)
- 10 requests/second for uncached queries (100ms each)
- With 95% cache hit rate: ~95 req/s sustained

**Horizontal Scaling**:

- Add read replicas for MySQL (route availability queries to replicas)
- Redis Cluster for distributed caching (shard by dealership UUID)
- Load balancer distributes requests across app servers

**Vertical Scaling**:

- Increase Redis memory to 2GB (supports 200,000 cache entries)
- Add more MySQL indexes if query patterns change
- Optimize slot interval (e.g., 60-minute intervals reduces queries by 50%)

### Monitoring Metrics

**Key Metrics to Track**:

1. Cache hit rate (target: >90%)
2. Average query time for `computeSlots()` (target: <100ms)
3. Redis memory usage (alert at >80% of 512MB)
4. MySQL slow query log (alert on queries >100ms)
5. API endpoint response time (p95 target: <50ms)

**Alerting Thresholds**:

- Cache hit rate drops below 80% → investigate cache invalidation frequency
- Query time exceeds 200ms → check for missing indexes or table locks
- Redis memory exceeds 400MB → consider increasing cache size or reducing TTL
- API p95 response time exceeds 100ms → investigate slow queries or cache issues

## Security Considerations

### Authentication & Authorization

**Authentication**:

- All availability endpoints require valid Sanctum bearer token
- Unauthenticated requests return 401 Unauthorized
- Token validation happens in middleware before reaching controller

**Authorization**:

- Both `customer` and `service_advisor` roles can query availability
- No role-based restrictions on availability queries (read-only operations)
- Dealership UUID must exist in database (validated by FormRequest)

### Input Validation

**UUID Validation**:

- All UUID parameters validated against RFC 4122 format
- Existence checks performed via `exists:table,column` rule
- Prevents SQL injection via parameterized queries

**Date/Time Validation**:

- Date parameters validated as Y-m-d format
- DateTime parameters validated as ISO 8601 format
- Past dates rejected with 422 error
- Prevents time-based attacks (e.g., querying historical data for reconnaissance)

**Rate Limiting**:

- Authenticated users: 300 requests/minute (global)
- Availability endpoints: No additional rate limiting (read-only, cached)
- Prevents abuse while allowing legitimate high-frequency queries

### Data Exposure

**What is Exposed**:

- Dealership UUIDs (public identifiers)
- Service type UUIDs (public identifiers)
- Aggregate counts (available_bays_count, available_technicians_count)
- Time slot availability (boolean: slot exists or not)

**What is NOT Exposed**:

- Internal integer IDs (always hidden)
- Customer appointment details (not included in availability queries)
- Specific bay/technician names in slot queries (only counts)
- Appointment notes or metadata

**Privacy Considerations**:

- Availability queries do not reveal which customers have appointments
- Slot counts are aggregates, not linked to specific bookings
- No PII exposed in availability responses

## Dependencies

### Internal Dependencies

**Laravel Framework**:

- `Illuminate\Support\Facades\Cache` - Redis caching with tag support
- `Illuminate\Database\Eloquent\Builder` - Query builder for overlap detection
- `Illuminate\Http\JsonResponse` - JSON response formatting
- `Carbon\Carbon` - DateTime manipulation and parsing

**Models**:

- `App\Models\Appointment` - Appointment data and relationships
- `App\Models\ServiceBay` - Service bay data and scopes
- `App\Models\Technician` - Technician data and specializations
- `App\Models\ServiceType` - Service type data and duration
- `App\Models\Dealership` - Dealership data

**Enums**:

- `App\Enums\AppointmentStatus` - Appointment status enumeration

**Exceptions**:

- `Illuminate\Database\Eloquent\ModelNotFoundException` - Thrown when UUID not found
- `Illuminate\Validation\ValidationException` - Thrown on validation failure

### External Dependencies

**Redis 7.x**:

- Purpose: LRU cache for slot queries
- Configuration: 512MB memory, allkeys-lru eviction policy
- Connection: Via `predis/predis` client library
- Fallback: Graceful degradation to direct DB queries on failure

**MySQL 8.0**:

- Purpose: Primary data store for appointments, bays, technicians
- Required Features: Composite indexes, datetime functions, subqueries
- Connection: Via Laravel's database layer (PDO)

**PHP Extensions**:

- `ext-redis` or `predis/predis` - Redis client
- `ext-pdo_mysql` - MySQL database driver
- `ext-json` - JSON encoding/decoding

### Service Dependencies

**AppointmentService** (consumer):

- Calls `isBayFree()` and `isTechnicianFree()` during booking
- Calls `invalidate()` after appointment mutations
- Dependency injection via constructor

**No External APIs**:

- Availability engine is fully self-contained
- No third-party API calls required
- No external service dependencies

## Implementation Checklist

### Story 5.1 — Overlap Detection Logic

- [ ] Implement `overlaps()` private method in AvailabilityService
- [ ] Implement `isBayFree()` public method
- [ ] Implement `isTechnicianFree()` public method
- [ ] Write unit tests for all overlap scenarios
- [ ] Write unit tests for edge cases (back-to-back, cancelled, completed)
- [ ] Verify idx_bay_window and idx_tech_window indexes are used (EXPLAIN)

### Story 5.2 — Available Service Bays Query

- [ ] Implement `getAvailableBays()` public method
- [ ] Create `GetServiceBaysRequest` FormRequest validator
- [ ] Create `ServiceBayAvailabilityResource` API resource
- [ ] Implement `serviceBays()` controller method
- [ ] Add route: `GET /api/v1/availability/service-bays`
- [ ] Write unit tests for bay filtering logic
- [ ] Write feature tests for API endpoint
- [ ] Verify query performance (<20ms target)

### Story 5.3 — Available Technicians Query

- [ ] Implement `getAvailableTechnicians()` public method
- [ ] Create `GetTechniciansRequest` FormRequest validator
- [ ] Create `TechnicianAvailabilityResource` API resource
- [ ] Implement `technicians()` controller method
- [ ] Add route: `GET /api/v1/availability/technicians`
- [ ] Write unit tests for technician qualification logic
- [ ] Write feature tests for API endpoint
- [ ] Verify query performance (<30ms target)

### Story 5.4 — Available Slots Endpoint with Redis Cache

- [ ] Implement `computeSlots()` private method
- [ ] Implement `getSlots()` public method with caching
- [ ] Implement `invalidate()` public method
- [ ] Create `GetSlotsRequest` FormRequest validator
- [ ] Create `AvailabilitySlotResource` API resource
- [ ] Implement `slots()` controller method
- [ ] Add route: `GET /api/v1/availability/slots`
- [ ] Configure Redis cache tags and TTL
- [ ] Write unit tests for slot generation algorithm
- [ ] Write unit tests for cache behavior
- [ ] Write integration tests for cache invalidation
- [ ] Write feature tests for API endpoint
- [ ] Verify end-to-end performance (<100ms uncached, <5ms cached)

### Additional Tasks

- [ ] Update routes/api.php with all availability endpoints
- [ ] Add OpenAPI documentation for all endpoints
- [ ] Create database seeders for test data
- [ ] Add logging for cache misses and slow queries
- [ ] Configure monitoring alerts for performance metrics
- [ ] Document cache key patterns in README
- [ ] Add PHPStan type hints for all methods
- [ ] Run Laravel Pint for code formatting
- [ ] Update .env.example with Redis configuration

## Acceptance Criteria Summary

### Story 5.1 Acceptance Criteria

✅ Overlap condition: `existing.start < new.end AND existing.end > new.start`
✅ Only `pending`, `confirmed`, `in_progress` appointments block slots
✅ `isBayFree()` returns `true` when no conflicting appointment exists
✅ `isTechnicianFree()` same logic for technicians
✅ Back-to-back appointments allowed (end == start does NOT overlap)

### Story 5.2 Acceptance Criteria

✅ Returns only `status=active` bays belonging to specified dealership
✅ Bays with conflicting appointments excluded
✅ Response format: `{ data: [{ uuid, name, bay_type }] }`
✅ Query uses idx_bay_window composite index

### Story 5.3 Acceptance Criteria

✅ Returns only `status=active` technicians at specified dealership
✅ Technician must have `technician_specializations` entry for service type
✅ Technicians with conflicting appointments excluded
✅ Response format: `{ data: [{ uuid, full_name, specializations: [...] }] }`
✅ Query uses idx_tech_window composite index

### Story 5.4 Acceptance Criteria

✅ Returns 30-minute interval slots from 08:00–18:00 UTC
✅ Only slots where at least 1 bay AND 1 qualified tech are free
✅ Result cached in Redis with TTL 60s
✅ Cache key pattern: `slots:{dealership}:{service_type}:{date}`
✅ Cache tags: `['availability', 'dealership:{uuid}']`
✅ Response includes: slot_start, slot_end, available_technicians_count, available_bays_count
✅ Cache invalidated on appointment create/update/delete

---

**Design Document Version**: 1.0
**Last Updated**: 2025-06-15
**Author**: Kiro AI Assistant
**Status**: Ready for Implementation
