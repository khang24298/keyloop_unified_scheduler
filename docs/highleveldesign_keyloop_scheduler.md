# 🏗️ High-Level System Design Document (Revised)

## Scenario A: Unified Service Scheduler

**Project:** Keyloop Technical Assessment — Appointment Scheduler
**Version:** 1.1.0 (Simplified Service Layer)
**Stack:** Laravel 13.x · MySQL 8.x · Redis 7.x · OpenAPI 3.1

---

## 1. Executive Summary

The Unified Service Scheduler replaces manual booking with a RESTful backend that enforces
**resource-constrained** appointment booking. A customer requests a service appointment for a
specific vehicle at a chosen dealership and time. The system checks real-time availability for
both a **ServiceBay** and a **qualified Technician** before persisting a confirmed Appointment.

### Core Business Rules

- A ServiceBay and a Technician must both be free for the full `estimated_duration_minutes`.
- A Technician is "qualified" when they have a `technician_specializations` row matching the `service_type_id`.
- Appointments are scoped per Dealership; a technician and service bay belong to one dealership.
- Auth uses Laravel Sanctum Bearer tokens with three roles: `customer`, `service_advisor`, and `technician`.
- All datetimes stored in UTC; timezone conversion is the client's responsibility.
- Appointments start as `pending` and require confirmation by service advisor or assigned technician before becoming `confirmed`.

### Real-World Assumptions & Clarifications

The following assumptions are based on common patterns in real-world appointment scheduling systems (e.g., Calendly, Acuity Scheduling, automotive service platforms like Openbay, RepairPal):

#### 1. Appointment Booking Flow

**Assumption:** Customers must select BOTH a specific technician AND a specific bay when booking.

- **Rationale:** This gives customers transparency and control, similar to selecting a specific barber or stylist.
- **Alternative considered:** Auto-assign resources server-side. Rejected because it reduces customer choice and makes the API less flexible.
- **Implementation:** `POST /appointments` requires both `technician_uuid` and `service_bay_uuid` in the request body.

#### 2. Appointment Status Transitions

**Assumption:** Status flow is: `pending` → `confirmed` → `in_progress` → `completed` OR `cancelled` (terminal states).

- **Rationale:** Matches real-world service workflows where appointments require confirmation by dealership staff before being worked on.
- **Rules:**
    - New bookings via `POST /appointments` start as `pending` and require confirmation by service advisor or assigned technician.
    - `pending` → `confirmed`: Only service_advisor or assigned technician can confirm.
    - `pending` → `cancelled`: Customer, service_advisor, or assigned technician can cancel.
    - `confirmed` → `in_progress`: Only assigned technician or service_advisor can start work.
    - `confirmed` → `cancelled`: Customer or service_advisor can cancel.
    - `in_progress` → `completed`: Only assigned technician or service_advisor can complete.
    - `cancelled` and `completed` are terminal — cannot be rescheduled or modified.
    - Only `confirmed` appointments can be rescheduled (not `pending`).
- **Implementation:** `AppointmentStatus` enum with `isTerminal()` method.

#### 3. Cancellation Policy

**Assumption:** No time-based cancellation restrictions (e.g., "must cancel 24h in advance").

- **Rationale:** Business rules vary widely; enforcing this at API level is premature. Can be added later via a `CancellationPolicy` service.
- **Current behavior:** Any `confirmed` or `in_progress` appointment can be cancelled at any time by the customer or service advisor.
- **Future enhancement:** Add `cancellation_deadline_hours` to `service_types` table and validate in `AppointmentService::cancel()`.

#### 4. Rescheduling Behavior

**Assumption:** Rescheduling is equivalent to cancelling + rebooking atomically.

- **Rationale:** Simplifies logic and ensures availability is re-checked (prevents double-booking).
- **Implementation:** `AppointmentService::reschedule()` performs:
    1. Validate appointment is not terminal
    2. Lock new bay + technician with `SELECT FOR UPDATE`
    3. Check availability for new window
    4. Update appointment record (same UUID, new times/resources)
    5. Invalidate cache for BOTH old and new dealership (if different)
- **Note:** Original appointment UUID is preserved (not a new appointment).

#### 5. Slot Granularity

**Assumption:** Slots are generated at 30-minute intervals from 08:00–18:00 UTC (10-hour window).

- **Rationale:** Industry standard for service appointments (automotive, medical, beauty).
- **Configurable:** These values should be moved to `config/scheduling.php`:
    ```php
    'business_hours' => [
        'start' => '08:00',
        'end' => '18:00',
        'interval_minutes' => 30,
    ]
    ```
- **Implementation:** `AvailabilityService::getSlots()` generates slots based on these constants.

#### 6. Overlapping Appointment Logic

**Assumption:** Appointments are considered overlapping if `existing.start < new.end AND existing.end > new.start`.

- **Rationale:** Standard interval overlap algorithm (used in Google Calendar, Outlook, etc.).
- **Edge cases:**
    - Appointment ending at 10:00 does NOT block appointment starting at 10:00 (back-to-back allowed).
    - Appointment starting at 09:00 DOES block appointment ending at 09:01 (any overlap blocks).
- **Implementation:** `AvailabilityService::overlaps()` private method.

#### 7. Technician Qualification

**Assumption:** A technician can perform a service ONLY if they have a `technician_specializations` row for that `service_type_id`.

- **Rationale:** Prevents booking a brake specialist for an oil change.
- **Flexibility:** A technician can have multiple specializations (many-to-many relationship).
- **Implementation:** `AvailabilityService::getAvailableTechnicians()` joins on `technician_specializations`.

#### 8. Service Bay Types

**Assumption:** Bay types (e.g., `general`, `electric`, `bodywork`) are informational only — no validation enforced.

- **Rationale:** Business rules for bay-to-service matching vary widely. Keeping it flexible for MVP.
- **Future enhancement:** Add `service_type_bay_requirements` table to enforce "EV service requires electric bay".
- **Current behavior:** Any `active` bay can be booked for any service type.

#### 9. Customer Vehicle Ownership

**Assumption:** A customer can only book appointments for vehicles they own.

- **Rationale:** Security and data privacy (prevent booking for someone else's vehicle).
- **Implementation:** `StoreAppointmentRequest::authorize()` validates `vehicle.customer_id == auth()->id()`.
- **Exception:** Service advisors can book for any customer/vehicle (role-based override).

#### 10. Timezone Handling

**Assumption:** All times stored in UTC; client is responsible for timezone conversion.

- **Rationale:** Simplifies backend logic and prevents DST bugs.
- **Dealership timezone:** Stored in `dealerships.timezone` for future use (e.g., generating local business hours).
- **API contract:** All `scheduled_start_at` and `scheduled_end_at` values are ISO 8601 UTC strings.
- **Future enhancement:** Add `GET /dealerships/{uuid}/business-hours` endpoint that returns slots in dealership local time.

#### 11. Concurrent Booking Race Conditions

**Assumption:** Last-write-wins is unacceptable; use pessimistic locking.

- **Rationale:** Two customers booking the same slot simultaneously must result in one success, one 409 error.
- **Implementation:** `AppointmentService::book()` uses `DB::transaction()` with `lockForUpdate()` on bay and technician rows.
- **Performance trade-off:** Slight latency increase (~10-50ms) for booking requests, but guarantees consistency.

#### 12. Cache Invalidation Strategy

**Assumption:** Invalidate entire dealership availability cache on any appointment mutation.

- **Rationale:** Surgical cache invalidation (specific slots) is complex and error-prone. Flush-all is simpler and cache rebuilds in <100ms.
- **Implementation:** `AvailabilityService::invalidate($dealershipUuid)` flushes all keys tagged with `dealership:{uuid}`.
- **Future optimization:** If cache rebuild becomes slow (>500ms), switch to event-driven invalidation with specific slot keys.

#### 13. Soft Deletes Behavior

**Assumption:** Soft-deleted records are treated as non-existent in all queries.

- **Rationale:** Allows data recovery without complicating business logic.
- **Scope:** Applied to `customers`, `vehicles`, `appointments` (user-facing entities).
- **NOT applied to:** `dealerships`, `service_types`, `technicians`, `service_bays` (operational data — use `status` field instead).
- **Implementation:** All queries use `whereNull('deleted_at')` automatically via Eloquent global scope.

#### 14. Email Notifications

**Assumption:** Email notifications are OUT OF SCOPE for MVP.

- **Rationale:** Requires email templates, queue workers, and external SMTP/SES configuration.
- **Future enhancement:** Add `AppointmentObserver` to dispatch `AppointmentConfirmed`, `AppointmentCancelled` events to queue.
- **Placeholder:** `notes` field can store "Email sent: yes/no" for manual tracking.

#### 15. Payment Integration

**Assumption:** Payment processing is OUT OF SCOPE for MVP.

- **Rationale:** Requires PCI compliance, Stripe/PayPal integration, and refund logic.
- **Future enhancement:** Add `payments` table with `appointment_id` FK and `status` (pending, paid, refunded).
- **Current behavior:** Appointments are free to book; payment happens offline.

#### 16. Multi-Dealership Customer Accounts

**Assumption:** A customer account is global (not scoped to a dealership).

- **Rationale:** Customers may visit multiple dealership locations (e.g., chain service centers).
- **Implementation:** `customers` table has no `dealership_id` FK. Appointments link customer to dealership per booking.

#### 17. User Roles and Permissions

**Assumption:** Three user roles with distinct permissions.

**Customer Role:**

- Can register and manage own profile
- Can register vehicles under their account
- Can book appointments (creates `pending` status)
- Can view own appointments only
- Can cancel own `pending` or `confirmed` appointments
- Can reschedule own `confirmed` appointments (not `pending`)

**Service Advisor Role:**

- Can view and manage ALL appointments at ANY dealership
- Can confirm any `pending` appointment
- Can cancel any appointment
- Can reschedule any appointment
- Can book appointments on behalf of customers

**Technician Role:**

- Can view only appointments assigned to them
- Can confirm `pending` appointments assigned to them
- Can update status of assigned appointments (`in_progress`, `completed`)
- Cannot book, cancel, or reschedule appointments
- Cannot view other technicians' appointments

- **Rationale:** Aligns with real-world dealership operations where technicians have limited administrative access.
- **Future enhancement:** Add `dealership_id` to `users` table to scope advisor and technician access per dealership.
- **Current behavior:** `RoleMiddleware` checks role; additional authorization in controllers/policies checks ownership.
- **Implementation:** Technicians have `user_id` FK linking to `users` table for authentication.

#### 18. Appointment Notes

**Assumption:** Notes are free-text, append-only (cancellation reason appends to existing notes).

- **Rationale:** Preserves audit trail without separate `appointment_history` table.
- **Format:** `"Original notes. [Cancelled 2025-06-15 14:30 UTC] Reason: Customer request."`
- **Implementation:** `AppointmentService::cancel()` appends to `notes` field with timestamp.

#### 19. Vehicle VIN Validation

**Assumption:** VIN must be exactly 17 alphanumeric characters (ISO 3779 standard).

- **Rationale:** Prevents typos and ensures data quality.
- **Implementation:** `StoreVehicleRequest` validates `vin` with regex `^[A-HJ-NPR-Z0-9]{17}$` (excludes I, O, Q to avoid confusion).
- **Storage:** VINs stored uppercase for consistency.

#### 20. Pagination Strategy

**Assumption:** Use cursor-based pagination (not offset-based).

- **Rationale:** Offset pagination breaks with real-time inserts (page drift). Cursor pagination is stable.
- **Implementation:** Laravel's `cursorPaginate()` on all list endpoints.
- **Response format:**
    ```json
    {
      "data": [...],
      "meta": {
        "next_cursor": "eyJpZCI6MTAwfQ",
        "per_page": 20
      }
    }
    ```

---

## 2. Architecture Overview

```
┌──────────────────────────────────────────────────────────┐
│              Client / OpenAPI (Swagger UI · cURL)        │
└──────────────────────────┬───────────────────────────────┘
                           │ HTTPS JSON
┌──────────────────────────▼───────────────────────────────┐
│                  Laravel 13.x Application                │
│                                                          │
│   routes/api.php                                         │
│       ↓ Middleware Stack                                 │
│   Http/Controllers/Api/V1/                               │
│       ↓ calls                                            │
│   Services/Domain/{Domain}/                              │
│       ↓ reads/writes                                     │
│   Models/  ←→  Redis Cache                               │
│       ↓                                                  │
│   Http/Resources/  →  JSON Response                      │
│                                                          │
└───────────────────┬──────────────────────┬───────────────┘
               MySQL 8.x               Redis 7.x
               (Persist)               (LRU Cache)
```

---

## 3. Directory Structure

```
app/
├── Http/
│   ├── Controllers/
│   │   └── Api/V1/
│   │       ├── AppointmentController.php
│   │       ├── AvailabilityController.php
│   │       ├── CustomerController.php
│   │       └── VehicleController.php
│   │
│   ├── Middleware/
│   │   ├── EnsureJsonResponse.php
│   │   ├── SanitizeRequestInput.php
│   │   └── RoleMiddleware.php
│   │
│   ├── Requests/
│   │   ├── Appointment/
│   │   │   ├── StoreAppointmentRequest.php
│   │   │   ├── RescheduleAppointmentRequest.php
│   │   │   └── CancelAppointmentRequest.php
│   │   ├── Availability/
│   │   │   └── CheckAvailabilityRequest.php
│   │   └── Customer/
│   │       ├── StoreCustomerRequest.php
│   │       └── UpdateCustomerRequest.php
│   │
│   └── Resources/
│       ├── AppointmentResource.php
│       ├── AvailabilitySlotResource.php
│       ├── CustomerResource.php
│       └── VehicleResource.php
│
├── Services/                          ← All business logic lives here
│   └── Domain/
│       ├── Scheduling/
│       │   ├── AppointmentService.php     # book, cancel, reschedule, find
│       │   └── AvailabilityService.php    # slots, free bays, free technicians
│       ├── Customer/
│       │   └── CustomerService.php        # register, update, fetch
│       └── Vehicle/
│           └── VehicleService.php         # add vehicle, list vehicles
│
├── Models/                            ← Eloquent models, thin, no logic
│   ├── Appointment.php
│   ├── Customer.php
│   ├── CustomerPreference.php
│   ├── Vehicle.php
│   ├── Dealership.php
│   ├── ServiceType.php
│   ├── ServiceBay.php
│   ├── Technician.php
│   └── TechnicianSpecialization.php
│
├── Exceptions/
│   ├── SlotUnavailableException.php
│   └── AppointmentConflictException.php
│
└── Enums/
    └── AppointmentStatus.php

routes/
└── api.php

database/
├── migrations/
└── seeders/

docs/
└── openapi.yaml
```

### What was removed (vs v1.0)

| Removed                            | Why                                                                              |
| ---------------------------------- | -------------------------------------------------------------------------------- |
| `Domain/{X}/Repositories/`         | Use Eloquent directly in services for MVP; add repo layer later if needed        |
| `Domain/{X}/DTOs/`                 | Pass arrays or typed parameters between service methods — simpler to read        |
| `Domain/{X}/Factories/`            | Use Eloquent `create()` directly; factory pattern can be added per-service later |
| `Domain/{X}/ValueObjects/`         | Inline the TimeWindow overlap check inside `AvailabilityService`                 |
| `SchedulingService` (orchestrator) | Each service is self-contained; controller calls the right service directly      |
| `Infrastructure/` folder           | No premature abstraction — add when truly needed (e.g. switching DB engine)      |

---

## 4. Request Flow (Simplified)

```
routes/api.php
    ↓
Middleware Stack
    ↓
FormRequest         → validates input, returns 422 on failure
    ↓
Controller          → calls ONE service method, returns ONE Resource
    ↓
Services/Domain/    → all business logic, queries, cache
    ↓
Eloquent Model      → DB read/write
    ↓
API Resource        → shapes JSON output
    ↓
JSON Response
```

**Rule: One controller method = one service method call = one Resource return.**
No logic leaks into controllers. No logic leaks into models.

---

## 5. Services Detail

### AppointmentService (`Services/Domain/Scheduling/AppointmentService.php`)

Handles the full appointment lifecycle.

```php
class AppointmentService
{
    public function __construct(private AvailabilityService $availability) {}

    public function book(array $data): Appointment
    {
        // 1. Re-check availability atomically
        // 2. Lock rows with SELECT FOR UPDATE
        // 3. INSERT appointment in same transaction
        // 4. Invalidate availability cache
    }

    public function cancel(Appointment $appointment, string $reason): Appointment { ... }

    public function reschedule(Appointment $appointment, array $data): Appointment { ... }

    public function find(string $uuid): Appointment { ... }

    public function listForCustomer(string $customerUuid, array $filters): LengthAwarePaginator { ... }
}
```

### AvailabilityService (`Services/Domain/Scheduling/AvailabilityService.php`)

Handles all read queries for available slots, bays, and technicians.

```php
class AvailabilityService
{
    public function getSlots(string $dealershipId, string $serviceTypeId, string $date): array
    {
        // Check Redis cache first, fallback to DB query, store result
    }

    public function getAvailableBays(string $dealershipId, Carbon $start, Carbon $end): Collection { ... }

    public function getAvailableTechnicians(string $dealershipId, string $serviceTypeId, Carbon $start, Carbon $end): Collection { ... }

    public function isBayFree(string $bayId, Carbon $start, Carbon $end): bool { ... }

    public function isTechnicianFree(string $technicianId, Carbon $start, Carbon $end): bool { ... }

    private function overlaps(Carbon $start, Carbon $end): Builder
    {
        // WHERE scheduled_start_at < $end AND scheduled_end_at > $start
    }
}
```

### CustomerService (`Services/Domain/Customer/CustomerService.php`)

```php
class CustomerService
{
    public function register(array $data): Customer { ... }
    public function update(Customer $customer, array $data): Customer { ... }
    public function findByUuid(string $uuid): Customer { ... }
}
```

### VehicleService (`Services/Domain/Vehicle/VehicleService.php`)

```php
class VehicleService
{
    public function addToCustomer(Customer $customer, array $data): Vehicle { ... }
    public function listForCustomer(Customer $customer): Collection { ... }
}
```

---

## 6. Controller Examples (Thin)

```php
// AppointmentController.php
class AppointmentController extends Controller
{
    public function __construct(private AppointmentService $appointments) {}

    public function store(StoreAppointmentRequest $request): JsonResponse
    {
        $appointment = $this->appointments->book($request->validated());
        return AppointmentResource::make($appointment)->response()->setStatusCode(201);
    }

    public function cancel(CancelAppointmentRequest $request, string $uuid): JsonResponse
    {
        $appointment = $this->appointments->find($uuid);
        $this->authorize('cancel', $appointment);
        return AppointmentResource::make(
            $this->appointments->cancel($appointment, $request->validated('reason'))
        )->response();
    }
}

// AvailabilityController.php
class AvailabilityController extends Controller
{
    public function __construct(private AvailabilityService $availability) {}

    public function slots(CheckAvailabilityRequest $request): JsonResponse
    {
        $slots = $this->availability->getSlots(
            $request->validated('dealership_uuid'),
            $request->validated('service_type_uuid'),
            $request->validated('date'),
        );
        return AvailabilitySlotResource::collection($slots)->response();
    }
}
```

---

## 7. Database Design

### 7.1 Entity Relationship

```
customers ──< customer_preferences
customers ──< vehicles
customers ──< appointments
dealerships ──< service_bays
dealerships ──< technicians
technicians ──< technician_specializations >── service_types
appointments >── customers
appointments >── vehicles
appointments >── dealerships
appointments >── service_types
appointments >── technicians
appointments >── service_bays
appointments ──< appointment_metadata
```

### 7.2 Migrations (Run Order)

```
001_create_customers_table
002_create_customer_preferences_table
003_create_vehicles_table
004_create_dealerships_table
005_create_service_types_table
006_create_service_bays_table
007_create_technicians_table
008_create_technician_specializations_table
009_create_appointments_table
010_create_appointment_metadata_table
```

### 7.3 Table Definitions

#### `customers`

| Column                               | Type            | Constraints        |
| ------------------------------------ | --------------- | ------------------ |
| id                                   | BIGINT UNSIGNED | PK, AUTO_INCREMENT |
| uuid                                 | CHAR(36)        | UNIQUE, NOT NULL   |
| first_name                           | VARCHAR(100)    | NOT NULL           |
| last_name                            | VARCHAR(100)    | NOT NULL           |
| email                                | VARCHAR(255)    | UNIQUE, NOT NULL   |
| phone                                | VARCHAR(30)     | NOT NULL           |
| created_at / updated_at / deleted_at | TIMESTAMP       | soft delete        |

Index: `uuid`, `email`

#### `customer_preferences` _(EAV — extend without altering customers table)_

| Column      | Type            | Constraints                         |
| ----------- | --------------- | ----------------------------------- |
| id          | BIGINT UNSIGNED | PK                                  |
| customer_id | BIGINT UNSIGNED | FK → customers.id ON DELETE CASCADE |
| key         | VARCHAR(100)    | NOT NULL                            |
| value       | TEXT            |                                     |

Index: UNIQUE `(customer_id, key)`

#### `vehicles`

| Column                               | Type              | Constraints                         |
| ------------------------------------ | ----------------- | ----------------------------------- |
| id                                   | BIGINT UNSIGNED   | PK                                  |
| uuid                                 | CHAR(36)          | UNIQUE, NOT NULL                    |
| customer_id                          | BIGINT UNSIGNED   | FK → customers.id ON DELETE CASCADE |
| vin                                  | VARCHAR(17)       | UNIQUE, NOT NULL                    |
| make                                 | VARCHAR(100)      | NOT NULL                            |
| model                                | VARCHAR(100)      | NOT NULL                            |
| year                                 | SMALLINT UNSIGNED | NOT NULL                            |
| license_plate                        | VARCHAR(20)       | nullable                            |
| created_at / updated_at / deleted_at | TIMESTAMP         |                                     |

Index: `uuid`, `vin`, `customer_id`

#### `dealerships`

| Column                  | Type            | Constraints            |
| ----------------------- | --------------- | ---------------------- |
| id                      | BIGINT UNSIGNED | PK                     |
| uuid                    | CHAR(36)        | UNIQUE, NOT NULL       |
| name                    | VARCHAR(255)    | NOT NULL               |
| address                 | VARCHAR(500)    |                        |
| city                    | VARCHAR(100)    |                        |
| phone                   | VARCHAR(30)     |                        |
| timezone                | VARCHAR(50)     | NOT NULL DEFAULT 'UTC' |
| created_at / updated_at | TIMESTAMP       |                        |

#### `service_types`

| Column                     | Type              | Constraints |
| -------------------------- | ----------------- | ----------- |
| id                         | BIGINT UNSIGNED   | PK          |
| uuid                       | CHAR(36)          | UNIQUE      |
| name                       | VARCHAR(255)      | NOT NULL    |
| description                | TEXT              | nullable    |
| estimated_duration_minutes | SMALLINT UNSIGNED | NOT NULL    |
| created_at / updated_at    | TIMESTAMP         |             |

#### `service_bays`

| Column                  | Type            | Constraints                           |
| ----------------------- | --------------- | ------------------------------------- |
| id                      | BIGINT UNSIGNED | PK                                    |
| uuid                    | CHAR(36)        | UNIQUE, NOT NULL                      |
| dealership_id           | BIGINT UNSIGNED | FK → dealerships.id ON DELETE CASCADE |
| name                    | VARCHAR(100)    | NOT NULL                              |
| bay_type                | VARCHAR(50)     | e.g. general, electric, bodywork      |
| status                  | ENUM            | active, maintenance, inactive         |
| created_at / updated_at | TIMESTAMP       |                                       |

Index: `(dealership_id, status)`

#### `technicians`

| Column                  | Type            | Constraints                           |
| ----------------------- | --------------- | ------------------------------------- |
| id                      | BIGINT UNSIGNED | PK                                    |
| uuid                    | CHAR(36)        | UNIQUE, NOT NULL                      |
| dealership_id           | BIGINT UNSIGNED | FK → dealerships.id ON DELETE CASCADE |
| first_name              | VARCHAR(100)    | NOT NULL                              |
| last_name               | VARCHAR(100)    | NOT NULL                              |
| email                   | VARCHAR(255)    | UNIQUE                                |
| status                  | ENUM            | active, on_leave, inactive            |
| created_at / updated_at | TIMESTAMP       |                                       |

Index: `(dealership_id, status)`

#### `technician_specializations`

| Column          | Type            | Constraints                             |
| --------------- | --------------- | --------------------------------------- |
| id              | BIGINT UNSIGNED | PK                                      |
| technician_id   | BIGINT UNSIGNED | FK → technicians.id ON DELETE CASCADE   |
| service_type_id | BIGINT UNSIGNED | FK → service_types.id ON DELETE CASCADE |

Index: UNIQUE `(technician_id, service_type_id)`

#### `appointments` _(most indexed table)_

| Column                               | Type            | Constraints                                           |
| ------------------------------------ | --------------- | ----------------------------------------------------- |
| id                                   | BIGINT UNSIGNED | PK                                                    |
| uuid                                 | CHAR(36)        | UNIQUE, NOT NULL                                      |
| customer_id                          | BIGINT UNSIGNED | FK → customers.id                                     |
| vehicle_id                           | BIGINT UNSIGNED | FK → vehicles.id                                      |
| dealership_id                        | BIGINT UNSIGNED | FK → dealerships.id                                   |
| service_type_id                      | BIGINT UNSIGNED | FK → service_types.id                                 |
| technician_id                        | BIGINT UNSIGNED | FK → technicians.id                                   |
| service_bay_id                       | BIGINT UNSIGNED | FK → service_bays.id                                  |
| scheduled_start_at                   | DATETIME        | NOT NULL (UTC)                                        |
| scheduled_end_at                     | DATETIME        | NOT NULL (UTC)                                        |
| status                               | ENUM            | pending, confirmed, in_progress, completed, cancelled |
| notes                                | TEXT            | nullable                                              |
| created_at / updated_at / deleted_at | TIMESTAMP       |                                                       |

**Indexes:**

```sql
INDEX idx_bay_window     (service_bay_id, scheduled_start_at, scheduled_end_at)
INDEX idx_tech_window    (technician_id, scheduled_start_at, scheduled_end_at)
INDEX idx_dealer_date    (dealership_id, scheduled_start_at, status)
INDEX idx_customer_appt  (customer_id, status)
UNIQUE INDEX idx_uuid    (uuid)
```

#### `appointment_metadata` _(EAV — future extensibility)_

| Column         | Type            | Constraints                            |
| -------------- | --------------- | -------------------------------------- |
| id             | BIGINT UNSIGNED | PK                                     |
| appointment_id | BIGINT UNSIGNED | FK → appointments.id ON DELETE CASCADE |
| key            | VARCHAR(100)    | NOT NULL                               |
| value          | TEXT            |                                        |

Index: UNIQUE `(appointment_id, key)`

### 7.4 Scaling Notes

- Extend entities via `_preferences` / `_metadata` EAV tables — avoids `ALTER TABLE` on hot tables
- All FKs defined at DB level (not just Eloquent) for data integrity
- Future: add read replica; services read from replica connection, writes to primary
- Partition candidate: `appointments` by `RANGE(YEAR(scheduled_start_at))` when rows exceed 10M

---

## 8. REST API Design

### Base Rules

- Base URL: `/api/v1/`
- All responses: `Content-Type: application/json`
- External IDs: UUID only — never expose integer PKs
- Timestamps: ISO 8601 UTC (`2025-06-15T09:00:00Z`)
- Pagination: cursor-based on list endpoints (`?cursor=&per_page=20`)
- Errors: RFC 7807 Problem Details

### Endpoints

#### Availability

| Method | Endpoint                            | Description                       |
| ------ | ----------------------------------- | --------------------------------- |
| GET    | `/api/v1/availability/slots`        | Available windows for a date      |
| GET    | `/api/v1/availability/technicians`  | Qualified free techs for a window |
| GET    | `/api/v1/availability/service-bays` | Free bays for a window            |

**GET /api/v1/availability/slots**

```
Query: dealership_uuid, service_type_uuid, date (YYYY-MM-DD)

Response 200:
{
  "data": [
    {
      "slot_start": "2025-06-15T09:00:00Z",
      "slot_end":   "2025-06-15T10:00:00Z",
      "available_technicians_count": 2,
      "available_bays_count": 3
    }
  ]
}
```

#### Appointments

| Method | Endpoint                                 | Description                         |
| ------ | ---------------------------------------- | ----------------------------------- |
| POST   | `/api/v1/appointments`                   | Book appointment (atomic)           |
| GET    | `/api/v1/appointments/{uuid}`            | Get single                          |
| GET    | `/api/v1/appointments`                   | List with filters + pagination      |
| PATCH  | `/api/v1/appointments/{uuid}/cancel`     | Cancel                              |
| PATCH  | `/api/v1/appointments/{uuid}/reschedule` | Reschedule (re-checks availability) |

**POST /api/v1/appointments**

```json
Request:
{
  "customer_uuid":     "...",
  "vehicle_uuid":      "...",
  "dealership_uuid":   "...",
  "service_type_uuid": "...",
  "technician_uuid":   "...",
  "service_bay_uuid":  "...",
  "scheduled_start_at":"2025-06-15T09:00:00Z",
  "notes":             "Check tire pressure"
}

Response 201:
{
  "data": {
    "uuid": "...",
    "status": "confirmed",
    "scheduled_start_at": "2025-06-15T09:00:00Z",
    "scheduled_end_at":   "2025-06-15T10:00:00Z",
    "customer":     { "uuid": "...", "full_name": "John Doe" },
    "vehicle":      { "uuid": "...", "vin": "1HGBH41JXMN109186", "make": "Honda", "model": "Civic", "year": 2022 },
    "technician":   { "uuid": "...", "full_name": "Jane Smith" },
    "service_bay":  { "uuid": "...", "name": "Bay 3" },
    "service_type": { "uuid": "...", "name": "Oil Change", "estimated_duration_minutes": 60 }
  }
}

Response 409 (RFC 7807):
{
  "type":   "https://api.unified-scheduler.com/errors/slot-unavailable",
  "title":  "Slot Unavailable",
  "status": 409,
  "detail": "No qualified technician available for Oil Change 09:00–10:00 UTC"
}
```

#### Customers / Vehicles

| Method | Endpoint                            | Description       |
| ------ | ----------------------------------- | ----------------- |
| POST   | `/api/v1/customers`                 | Register customer |
| GET    | `/api/v1/customers/{uuid}`          | Get profile       |
| PATCH  | `/api/v1/customers/{uuid}`          | Update profile    |
| POST   | `/api/v1/customers/{uuid}/vehicles` | Register vehicle  |
| GET    | `/api/v1/customers/{uuid}/vehicles` | List vehicles     |

---

## 9. Middleware Stack

Applied in order per request:

```
1. EnsureJsonResponse       Forces Accept: application/json, returns 406 otherwise
2. TrustProxies             Laravel built-in (load balancer support)
3. ThrottleRequests         60 req/min (unauthenticated IP)
                            300 req/min (authenticated user)
                            10 req/min  (POST /appointments — abuse guard)
4. SanitizeRequestInput     Trim whitespace, strip control characters
5. ValidateJsonContentType  Enforce on POST/PATCH/PUT
6. Authenticate (Sanctum)   Bearer token → sets $request->user()
7. AuthorizeRole            Gate check per route group
8. EnsureOwnership          Customer accesses only their own resources
```

---

## 10. Cache Layer (Redis LRU)

```ini
# redis.conf
maxmemory 512mb
maxmemory-policy allkeys-lru
```

**Pattern: Cache-Aside (lazy load)**

- Service checks Redis first → on miss, queries DB → stores result
- On any appointment mutation → flush related availability keys via tags

| Cache Key Pattern                           | TTL   | Invalidated By                |
| ------------------------------------------- | ----- | ----------------------------- |
| `slots:{dealership}:{service_type}:{date}`  | 60s   | POST/PATCH appointment        |
| `tech:available:{dealership}:{start}:{end}` | 30s   | appointment created/cancelled |
| `bay:available:{dealership}:{start}:{end}`  | 30s   | appointment created/cancelled |
| `service_types:all`                         | 3600s | service_type updated          |
| `customer:{uuid}`                           | 300s  | customer updated              |

**Inside AvailabilityService:**

```php
public function getSlots(string $dealershipUuid, string $serviceTypeUuid, string $date): array
{
    $key = "slots:{$dealershipUuid}:{$serviceTypeUuid}:{$date}";

    return Cache::tags(["availability", "dealership:{$dealershipUuid}"])
        ->remember($key, 60, function () use ($dealershipUuid, $serviceTypeUuid, $date) {
            return $this->querySlots($dealershipUuid, $serviceTypeUuid, $date);
        });
}

public function invalidate(string $dealershipUuid): void
{
    Cache::tags(["dealership:{$dealershipUuid}"])->flush();
}
```

---

## 11. Design Patterns

### SOLID

| Principle                     | Application                                                                                                               |
| ----------------------------- | ------------------------------------------------------------------------------------------------------------------------- |
| **S** — Single Responsibility | Each service owns one domain; `AvailabilityService` only checks availability, `AppointmentService` only manages lifecycle |
| **O** — Open/Closed           | Add new service domains without modifying existing ones                                                                   |
| **L** — Liskov Substitution   | Any Eloquent model can be replaced by an extended version without breaking services                                       |
| **I** — Interface Segregation | Controllers inject only the service they need; no god-class dependencies                                                  |
| **D** — Dependency Inversion  | Controllers depend on `AppointmentService` interface bound in `AppServiceProvider`                                        |

### Factory Pattern (lightweight — inside services)

No dedicated Factory class upfront. Use Eloquent `create()` inside services. When state-specific creation becomes complex, extract a Factory class per domain.

```php
// In AppointmentService::book()
$appointment = Appointment::create([
    'uuid'               => Str::uuid(),
    'status'             => AppointmentStatus::CONFIRMED->value,
    'scheduled_end_at'   => Carbon::parse($data['scheduled_start_at'])
                              ->addMinutes($serviceType->estimated_duration_minutes),
    ...
]);
```

### Builder Pattern (inline query scopes)

No dedicated QueryBuilder class upfront. Use Eloquent local scopes on the model. Extract to a builder class only when scope chains become long.

```php
// Appointment model scopes
public function scopeForDealership(Builder $q, string $id): Builder { ... }
public function scopeInDateRange(Builder $q, Carbon $from, Carbon $to): Builder { ... }
public function scopeWithStatus(Builder $q, AppointmentStatus $status): Builder { ... }

// Usage inside AppointmentService::listForCustomer()
return Appointment::forDealership($dealershipId)
    ->inDateRange($from, $to)
    ->withStatus(AppointmentStatus::CONFIRMED)
    ->cursorPaginate($perPage);
```

---

## 12. Observability

### Logging (structured JSON, Laravel channels)

```json
{
    "timestamp": "2025-06-15T09:01:23Z",
    "level": "info",
    "event": "appointment.created",
    "appointment_uuid": "abc-123",
    "customer_uuid": "xyz-456",
    "dealership_uuid": "def-789",
    "service_type": "Oil Change",
    "duration_ms": 143
}
```

### Health Check

`GET /api/v1/health` — returns DB, Redis, and queue status.

### Dev vs Prod

- **Dev:** Laravel Telescope (request inspection, query monitor)
- **Prod:** OpenTelemetry SDK → Jaeger or Grafana Tempo for traces

---

## 13. General Rules for Low-Level Design

### Code Rules

1. **No business logic in Controllers** — one service method call, return one Resource
2. **No raw SQL** — Eloquent + Query Builder only; complex queries as model scopes
3. **No direct `Cache::` calls in Controllers** — only inside Domain Services
4. **Enums for all status fields** — `AppointmentStatus::CONFIRMED`, never raw strings
5. **All public service methods have typed parameters and return types**

### Database Rules

6. **Never expose integer IDs in API responses** — UUID only
7. **All FK columns must have a DB-level constraint** — not just Eloquent relations
8. **Migrations are append-only** — no modifying files after deployment
9. **Soft deletes on all customer-facing entities** — `deleted_at` mandatory

### API Rules

10. **Versioned routes** — all endpoints under `/api/v1/`
11. **Availability and booking are separate endpoints** — never one endpoint that does both
12. **POST /appointments re-checks availability inside a DB transaction** — never trust the client-provided slot as already free
13. **Pagination is mandatory** on all list endpoints

### Cache Rules

14. **TTLs defined in `config/cache_keys.php`** — never hardcode values inline
15. **Invalidation via tag flush** — never try to delete individual keys after a write

### Security Rules

16. **Input validation via FormRequest** — never in Controller body
17. **Authorization via Laravel Policies** — never raw role checks in business logic
18. **Rate limit keys include route slug** — one heavy endpoint can't exhaust another's budget

---

## 14. Epic / Feature / Story Breakdown

### EPIC 1: Foundation & Infrastructure

**Feature 1.1 — Project Scaffold**

- Story: Initialize Laravel 13.x project with `Services/Domain/` directory structure
- Story: Configure MySQL, Redis, Sanctum, and queue driver
- Story: Setup Docker Compose (app + mysql + redis + swagger-ui)
- Story: Configure PHPStan, Pint, and Pest

**Feature 1.2 — Base Middleware**

- Story: Implement EnsureJsonResponse, SanitizeRequestInput, RoleMiddleware
- Story: Configure per-route rate limits (ThrottleRequests)

**Feature 1.3 — Observability Bootstrap**

- Story: Configure structured JSON logging channel
- Story: Implement GET /api/v1/health endpoint
- Story: Install Laravel Telescope for development

---

### EPIC 2: Customer & Vehicle Domain

**Feature 2.1 — Customer Management**

- Story: Migrations for `customers` and `customer_preferences`
- Story: Customer model (HasUuid trait, soft delete)
- Story: CustomerService: register, update, findByUuid
- Story: POST /api/v1/customers with StoreCustomerRequest
- Story: GET /api/v1/customers/{uuid} and PATCH
- Story: Unit tests for CustomerService
- Story: Feature tests for customer endpoints

**Feature 2.2 — Vehicle Management**

- Story: Migration for `vehicles` with FK to customers
- Story: VehicleService: addToCustomer, listForCustomer
- Story: POST /api/v1/customers/{uuid}/vehicles
- Story: GET /api/v1/customers/{uuid}/vehicles
- Story: Unit + feature tests

---

### EPIC 3: Availability Domain

**Feature 3.1 — Resource Catalog Migrations**

- Story: Migrations for dealerships, service_types, service_bays, technicians, technician_specializations
- Story: All models with FK constraints and indexes
- Story: Seeders with realistic test data

**Feature 3.2 — Availability Service**

- Story: AvailabilityService.getSlots() — compute open windows from DB
- Story: AvailabilityService.getAvailableBays() — query free bays for window
- Story: AvailabilityService.getAvailableTechnicians() — qualified + free techs
- Story: AvailabilityService.isBayFree() and isTechnicianFree() — used internally by AppointmentService
- Story: Redis cache integration with tag-based invalidation
- Story: Unit tests for overlap detection logic

**Feature 3.3 — Availability API**

- Story: GET /api/v1/availability/slots (cached)
- Story: GET /api/v1/availability/technicians
- Story: GET /api/v1/availability/service-bays
- Story: Feature tests for all availability endpoints
- Story: Cache hit/miss integration tests

---

### EPIC 4: Scheduling Domain (Core)

**Feature 4.1 — Appointment Booking**

- Story: Migrations for `appointments` and `appointment_metadata` with all indexes
- Story: Appointment model, AppointmentStatus enum, local scopes
- Story: AppointmentService.book() — atomic transaction, row lock, cache invalidate
- Story: POST /api/v1/appointments with StoreAppointmentRequest
- Story: Unit tests for AppointmentService.book() (success + conflict cases)
- Story: Feature tests for POST (201, 409, 422, 403)

**Feature 4.2 — Appointment Retrieval**

- Story: AppointmentService.find() and listForCustomer()
- Story: GET /api/v1/appointments/{uuid} with ownership policy
- Story: GET /api/v1/appointments with filter + cursor pagination
- Story: Feature tests for retrieval

**Feature 4.3 — Appointment Lifecycle**

- Story: AppointmentService.cancel() and reschedule()
- Story: PATCH /api/v1/appointments/{uuid}/cancel
- Story: PATCH /api/v1/appointments/{uuid}/reschedule (full re-check)
- Story: Cache invalidation on cancel and reschedule
- Story: Unit + feature tests for lifecycle

---

### EPIC 5: API Documentation & Test Harness

**Feature 5.1 — OpenAPI Specification**

- Story: Write full OpenAPI 3.1 YAML for all endpoints and schemas
- Story: Serve Swagger UI at `/api/docs`

**Feature 5.2 — Test Harness**

- Story: README with cURL examples for each endpoint
- Story: End-to-end test: check slots → pick slot → book → cancel

---

### EPIC 6: Quality & Hardening

- Story: EXPLAIN analysis on availability overlap queries (verify index usage)
- Story: Load test cache ON vs OFF for /availability/slots
- Story: Mass-assignment audit on all models
- Story: FormRequest authorization audit
- Story: Rate limit smoke test

---

## 15. Technology Justification

| Technology      | Version | Justification                                                                     |
| --------------- | ------- | --------------------------------------------------------------------------------- |
| Laravel         | 13.x    | Mature PHP framework, first-class Eloquent, Sanctum, Telescope, Pest integration  |
| MySQL           | 8.x     | ACID, row-level locking for atomic booking, composite indexes for overlap queries |
| Redis           | 7.x     | Sub-millisecond read, native LRU eviction, tag-based key grouping                 |
| Laravel Sanctum | Latest  | Lightweight Bearer token auth — no OAuth complexity for this scope                |
| Pest PHP        | 3.x     | Expressive test syntax, parallel execution, great Laravel integration             |
| PHPStan         | Level 8 | Static analysis for type safety without runtime overhead                          |
| OpenAPI 3.1     | —       | Replaces FE layer — interactive docs + request/response contract                  |
| Docker Compose  | —       | Reproducible local environment: app + mysql + redis + swagger-ui                  |

---

_Document Version: 1.1.0 — Simplified service layer. Ready for sprint planning._
