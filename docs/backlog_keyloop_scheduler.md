# 📋 Product Backlog — Keyloop Unified Service Scheduler

**Version:** 1.0.0 | **Roles:** Tech Lead + Product Owner
**Stack:** Laravel 13.x · MySQL 8.0 · Redis 7.x · Docker

---

## 📌 Quick Reference: Key Assumptions

> **Note:** Detailed assumptions and rationale are documented in `highleveldesign_keyloop_scheduler.md` Section 1.

| Topic               | Assumption                                              | Impact                                                               |
| ------------------- | ------------------------------------------------------- | -------------------------------------------------------------------- |
| **Booking Flow**    | Customer selects specific technician + bay              | Required fields in `POST /appointments`                              |
| **Initial Status**  | New bookings start as `pending` (require confirmation)  | Service advisors/technicians must confirm before `confirmed`         |
| **Confirmation**    | Only service_advisor or assigned technician can confirm | New endpoint: `PATCH /appointments/{uuid}/confirm`                   |
| **Terminal States** | `cancelled` and `completed` cannot be modified          | Reschedule validation must check status                              |
| **User Roles**      | Three roles: customer, service_advisor, technician      | Technicians can view/confirm assigned appointments only              |
| **Slot Intervals**  | 30-minute slots, 08:00–18:00 UTC                        | Configurable in `config/scheduling.php`                              |
| **Overlap Logic**   | Back-to-back allowed (end=start OK)                     | `existing.start < new.end AND existing.end > new.start`              |
| **Bay Types**       | Informational only, no validation                       | Any active bay can be used for any service                           |
| **Timezone**        | All times in UTC, client handles conversion             | `dealerships.timezone` stored but not enforced                       |
| **Concurrency**     | Pessimistic locking on booking                          | `SELECT FOR UPDATE` in transaction                                   |
| **Cache Strategy**  | Flush entire dealership cache on mutation               | Tag-based invalidation: `dealership:{uuid}`                          |
| **Soft Deletes**    | Applied to customers, vehicles, appointments            | NOT applied to dealerships, technicians, bays (use `status` instead) |
| **Notifications**   | Out of scope for MVP                                    | Use `notes` field for manual tracking                                |
| **Payment**         | Out of scope for MVP                                    | Appointments are free to book                                        |
| **VIN Format**      | Exactly 17 alphanumeric chars, uppercase                | Regex validation in `StoreVehicleRequest`                            |
| **Pagination**      | Cursor-based (not offset)                               | Stable under concurrent inserts                                      |

---

## Implementation Order & Dependency Map

```
EPIC 1: Foundation            (no dependencies — start here)
    │
    ▼
EPIC 2: Database Schema       (depends on EPIC 1)
    │
    ├─────────────────────────────────┐
    ▼                                 ▼
EPIC 3: Customer Domain        EPIC 5: Availability Engine
    │                                 │
    ▼                                 │
EPIC 4: Vehicle Domain                │
    │                                 │
    └──────────────┬──────────────────┘
                   ▼
           EPIC 6: Core Booking       (depends on EPIC 2, 3, 4, 5)
                   │
                   ▼
           EPIC 7: Appointment Lifecycle  (depends on EPIC 6)
                   │
                   ▼
           EPIC 8: OpenAPI & Test Harness (depends on EPIC 6, 7)
                   │
                   ▼
           EPIC 9: Hardening & Observability (depends on EPIC 8)
```

### Parallel Tracks

| Track       | Epics           | Can start simultaneously after  |
| ----------- | --------------- | ------------------------------- |
| **Track A** | EPIC 3 → EPIC 4 | EPIC 2 complete                 |
| **Track B** | EPIC 5          | EPIC 2 complete                 |
| **Merge**   | EPIC 6          | Track A + Track B both complete |

---

## EPIC 1 — Foundation & Infrastructure ✅ COMPLETE

> **Goal:** Runnable Laravel 13 app inside Docker. Nothing built, everything wired.
> **Dependency:** None — start immediately.
> **Estimate:** 2–3 days

---

### Story 1.1 — Project Scaffold & Docker

**As a** developer
**I want** a Laravel 13 app running in Docker with MySQL and Redis
**So that** all team members have an identical reproducible environment

**Acceptance Criteria:**

- [x] `make up` starts all 4 containers (app, nginx, mysql, redis) without errors
- [x] `make down` stops all containers cleanly
- [x] MySQL 8.0 and Redis 7 are accessible from within the app container
- [x] `make shell` opens bash in the app container

**Testing Checklist:**

- [x] `docker-compose ps` shows all containers as healthy
- [x] `docker-compose exec app php --version` returns PHP 8.3.x
- [x] `docker-compose exec app php artisan --version` returns Laravel 13.x
- [x] MySQL health check passes: `docker-compose exec mysql mysqladmin ping`
- [x] Redis health check passes: `docker-compose exec redis redis-cli ping` → PONG
- [x] Redis LRU policy confirmed: `docker-compose exec redis redis-cli config get maxmemory-policy` → allkeys-lru

---

### Story 1.2 — Base Middleware Stack

**As a** developer
**I want** all API requests to be guarded by JSON enforcement, input sanitization, and rate limiting
**So that** no controller needs to repeat these concerns

**Acceptance Criteria:**

- [x] Any request without `Accept: application/json` gets forced to JSON (EnsureJsonResponse)
- [x] Request input is trimmed and stripped of HTML tags (SanitizeRequestInput)
- [x] Unauthenticated routes: 60 req/min per IP
- [x] Authenticated routes: 300 req/min per user
- [x] `POST /appointments` specifically: 10 req/min per user
- [x] RoleMiddleware returns 403 with RFC 7807 body for wrong role

**Testing Checklist:**

- [x] `curl http://localhost:8000/api/v1/health` returns JSON (not HTML)
- [x] Send `<script>alert(1)</script>` in request body → assert stripped in handler
- [x] Exceed 60 requests from same IP → assert 429 response
- [x] Feature test: `RoleMiddleware` with `customer` role accessing `service_advisor` route → 403
- [x] Feature test: Valid role passes through without modification

---

### Story 1.3 — Health Check Endpoint

**As a** DevOps engineer
**I want** a `/api/v1/health` endpoint
**So that** load balancers and monitoring tools can verify the app is alive

**Acceptance Criteria:**

- [x] `GET /api/v1/health` returns `200` with `{ status, db, cache }` when all healthy
- [x] Returns `503` if DB or Redis is unreachable

**Testing Checklist:**

- [x] `GET /api/v1/health` → `{ "status": "ok", "db": "ok", "cache": "ok" }`
- [x] Feature test: Mock DB failure → response contains `"db": "error"`
- [x] Feature test: Mock Redis failure → response contains `"cache": "error"`
- [x] Response time < 200ms

---

### Story 1.4 — Global Exception Handling (RFC 7807)

**As a** API consumer
**I want** all errors to follow RFC 7807 Problem Details format
**So that** error handling is consistent and parseable without reading docs

**Acceptance Criteria:**

- [x] `ModelNotFoundException` → 404 with `type`, `title`, `status`, `detail`
- [x] `ValidationException` → 422 with `errors` map
- [x] `SlotUnavailableException` → 409
- [x] `HttpException` (403, 401, 405) → correct status with RFC 7807 body
- [x] No stack traces exposed in production (`APP_DEBUG=false`)

**Testing Checklist:**

- [x] Feature test: `GET /api/v1/appointments/invalid-uuid` → 404 RFC 7807
- [x] Feature test: `POST` with missing fields → 422 with field-level `errors`
- [x] Feature test: `POST /appointments` with conflict → 409 RFC 7807
- [x] Unit test: Each exception class renders correct HTTP status
- [x] Assert no `exception` key in response body when `APP_DEBUG=false`

---

### Story 1.5 — Authentication Setup (Laravel Sanctum)

**As a** user
**I want** to authenticate using a Bearer token
**So that** only authorized users can access protected endpoints

**Acceptance Criteria:**

- [x] `users` table has a `role` column (`customer`, `service_advisor`)
- [x] Sanctum token issuance works (create token via Tinker for testing)
- [x] Protected routes return 401 without a valid token
- [x] Valid token resolves `$request->user()` correctly

**Testing Checklist:**

- [x] Feature test: `GET /api/v1/appointments` without token → 401
- [x] Feature test: `GET /api/v1/appointments` with valid token → not 401
- [x] Feature test: Expired/invalid token → 401
- [x] Unit test: `users.role` defaults to `customer`
- [x] Assert `users` migration includes: `id`, `uuid`, `name`, `email`, `password`, `role`, timestamps

---

## EPIC 2 — Database Schema & Migrations ✅ COMPLETE

> **Goal:** All tables exist with correct FKs, indexes, and soft deletes.
> **Dependency:** EPIC 1 complete.
> **Estimate:** 2–3 days

---

### Story 2.1 — Core Reference Tables

**As a** developer
**I want** `dealerships`, `service_types` tables with Eloquent models
**So that** all downstream entities have a reference anchor

**Acceptance Criteria:**

- [x] Migrations run cleanly on a fresh DB (`make migrate`)
- [x] `dealerships`: id, uuid (UNIQUE), name, address, city, phone, timezone (DEFAULT UTC), timestamps
- [x] `service_types`: id, uuid (UNIQUE), name, description, estimated_duration_minutes (SMALLINT UNSIGNED), timestamps
- [x] Both models have `HasUuid` trait, guarded `id`, fillable list explicit

**Testing Checklist:**

- [x] `php artisan migrate:fresh` completes without error
- [x] Unit test: `Dealership::create([...])` generates a UUID automatically
- [x] Unit test: `ServiceType::create([...])` generates a UUID automatically
- [x] DB assertion: `dealerships.uuid` column has UNIQUE constraint
- [x] DB assertion: `service_types.estimated_duration_minutes` is SMALLINT UNSIGNED NOT NULL

---

### Story 2.2 — Customer & Preferences Tables

**As a** developer
**I want** `customers` and `customer_preferences` tables
**So that** customer data is stored separately from extendable attributes

**Acceptance Criteria:**

- [x] `customers`: id, uuid (UNIQUE), first_name, last_name, email (UNIQUE), phone, timestamps, soft delete
- [x] `customer_preferences`: id, customer_id (FK CASCADE), key, value — UNIQUE(customer_id, key)
- [x] Index on `customers.email` and `customers.uuid`

**Testing Checklist:**

- [x] Unit test: Deleting a customer soft-deletes (record still in DB with `deleted_at`)
- [x] Unit test: Deleting a customer cascades to `customer_preferences`
- [x] DB assertion: `customers.email` has UNIQUE constraint
- [x] DB assertion: FK on `customer_preferences.customer_id` with ON DELETE CASCADE
- [x] Feature test: Duplicate email insertion throws integrity exception

---

### Story 2.3 — Vehicles Table

**As a** developer
**I want** a `vehicles` table linked to customers
**So that** each customer can have multiple registered vehicles

**Acceptance Criteria:**

- [x] `vehicles`: id, uuid (UNIQUE), customer_id (FK CASCADE), vin (UNIQUE, 17 chars), make, model, year (SMALLINT), license_plate (nullable), timestamps, soft delete
- [x] Indexes on `uuid`, `vin`, `customer_id`

**Testing Checklist:**

- [x] Unit test: Vehicle belongs to Customer relationship works
- [x] Unit test: Customer has many Vehicles relationship works
- [x] DB assertion: `vehicles.vin` UNIQUE constraint
- [x] DB assertion: `vehicles.customer_id` FK with ON DELETE CASCADE
- [x] Feature test: Duplicate VIN insertion throws integrity exception

---

### Story 2.4 — Service Bays & Technicians Tables

**As a** developer
**I want** `service_bays` and `technicians` tables scoped to dealerships
**So that** each dealership has its own resource pool

**Acceptance Criteria:**

- [x] `service_bays`: id, uuid, dealership_id (FK CASCADE), name, bay_type (VARCHAR 50), status ENUM(active, maintenance, inactive), timestamps
- [x] `technicians`: id, uuid, dealership_id (FK CASCADE), first_name, last_name, email (UNIQUE), status ENUM(active, on_leave, inactive), timestamps
- [x] `technician_specializations`: id, technician_id (FK CASCADE), service_type_id (FK CASCADE) — UNIQUE(technician_id, service_type_id)
- [x] Composite index on `(dealership_id, status)` for both tables

**Testing Checklist:**

- [x] Unit test: ServiceBay belongs to Dealership
- [x] Unit test: Technician belongs to Dealership
- [x] Unit test: Technician has many Specializations
- [x] DB assertion: `(dealership_id, status)` composite index exists on both tables
- [x] DB assertion: `technician_specializations` UNIQUE constraint on (technician_id, service_type_id)
- [x] Unit test: Deleting dealership cascades to its service bays and technicians

---

### Story 2.5 — Appointments Table

**As a** developer
**I want** the `appointments` table with all FK constraints and performance indexes
**So that** bookings are stored with full relational integrity and fast overlap queries

**Acceptance Criteria:**

- [x] `appointments`: id, uuid (UNIQUE), customer_id, vehicle_id, dealership_id, service_type_id, technician_id, service_bay_id (all FKs RESTRICT), scheduled_start_at (DATETIME UTC), scheduled_end_at (DATETIME UTC), status ENUM(pending,confirmed,in_progress,completed,cancelled), notes (nullable TEXT), timestamps, soft delete
- [x] `appointment_metadata`: id, appointment_id (FK CASCADE), key, value — UNIQUE(appointment_id, key)
- [x] All 5 indexes created (see DB design section of HLD)

**Testing Checklist:**

- [x] DB assertion: `(service_bay_id, scheduled_start_at, scheduled_end_at)` index exists
- [x] DB assertion: `(technician_id, scheduled_start_at, scheduled_end_at)` index exists
- [x] DB assertion: `(dealership_id, scheduled_start_at, status)` index exists
- [x] DB assertion: `(customer_id, status)` index exists
- [x] Unit test: Appointment belongs to Customer, Vehicle, Technician, ServiceBay, ServiceType, Dealership
- [x] Unit test: AppointmentStatus enum covers all 5 values
- [x] Unit test: `AppointmentStatus::CANCELLED->isTerminal()` returns true
- [x] Unit test: `AppointmentStatus::CONFIRMED->isTerminal()` returns false

---

### Story 2.6 — Database Seeders

**As a** developer
**I want** seeders with realistic data
**So that** the app is testable end-to-end without manual data entry

**Acceptance Criteria:**

- [x] `make migrate-fresh` seeds: 2 dealerships, 5 service types, 10 service bays, 10 technicians with specializations, 5 customers, 3 vehicles per customer
- [x] Each technician has 2–3 specializations covering different service types
- [x] Seeder is idempotent (can run multiple times without duplicates)

**Testing Checklist:**

- [x] `php artisan migrate:fresh --seed` completes without error
- [x] Assert seeded counts via `php artisan tinker`: `Dealership::count()` = 2, etc.
- [x] Assert at least one technician qualified for every service type
- [x] Assert service bays spread across both dealerships

---

## EPIC 3 — Customer Domain ✅ COMPLETE

> **Goal:** Full CRUD for customers via REST API.
> **Dependency:** EPIC 2 complete.
> **Parallel:** Can run alongside EPIC 5 (Availability Engine).
> **Estimate:** 2 days

---

### Story 3.1 — Register Customer

**As a** service advisor
**I want** to register a new customer with login credentials
**So that** they can book appointments and access their account

**Acceptance Criteria:**

- [x] `POST /api/v1/customers` creates customer with User account, returns 201 with CustomerResource
- [x] Validates: first_name, last_name (required, string, max 100), email (required, valid, unique), phone (required), password (required, min 8), password_confirmation (required, must match)
- [x] Creates User with role `customer` and Customer profile linked via `user_id`
- [x] Returns UUID — never integer ID
- [x] Duplicate email returns 422 with field error (not 500)
- [x] Password mismatch returns 422 with field error

**Testing Checklist:**

- [x] Feature test: Valid payload with password → 201, response has `uuid`, `first_name`, `last_name`, `email`
- [x] Feature test: Missing `email` → 422 with `errors.email`
- [x] Feature test: Invalid email format → 422
- [x] Feature test: Duplicate email → 422 with `errors.email` "already taken"
- [x] Feature test: Password mismatch → 422 with `errors.password`
- [x] Feature test: Password too short → 422 with `errors.password`
- [x] Feature test: Response does not contain `id` (integer)
- [x] Feature test: Customer can login with registered email/password
- [x] Unit test: `CustomerService::register()` creates both User and Customer in transaction
- [x] Unit test: User has role `customer` and Customer has `user_id` FK

---

### Story 3.2 — Get & Update Customer

**As a** customer
**I want** to view and update my profile
**So that** my contact details are always current

**Acceptance Criteria:**

- [x] `GET /api/v1/customers/{uuid}` returns 200 with CustomerResource
- [x] `PATCH /api/v1/customers/{uuid}` updates first_name, last_name, phone (email NOT updatable)
- [x] Customer can only access their own profile (403 for others)
- [x] Non-existent UUID → 404 RFC 7807
- [x] Soft-deleted customer → 404

**Testing Checklist:**

- [x] Feature test: `GET` own profile → 200
- [x] Feature test: `GET` another customer's profile as `customer` role → 403
- [x] Feature test: `GET` non-existent UUID → 404 RFC 7807
- [x] Feature test: `PATCH` with new phone → 200, phone updated in DB
- [x] Feature test: `PATCH` with `email` field → email field ignored (no change)
- [x] Feature test: `PATCH` soft-deleted customer → 404
- [x] Unit test: `CustomerService::update()` invalidates Redis cache for customer UUID
- [x] Unit test: `CustomerService::findByUuid()` hits Redis on second call

---

### Story 3.5 — Register Technician (NEW)

**As a** service advisor
**I want** to register a new technician with login credentials and specializations
**So that** they can login, view assigned appointments, and confirm bookings

**Acceptance Criteria:**

- [ ] `POST /api/v1/technicians` creates technician with User account, returns 201 with TechnicianResource
- [ ] Validates: first_name, last_name (required, string, max 100), email (required, valid, unique), phone (required), password (required, min 8), password_confirmation (required, must match), dealership_uuid (required, valid), specializations (required, array of service_type UUIDs)
- [ ] Creates User with role `technician` and Technician profile linked via `user_id`
- [ ] Creates `technician_specializations` records for each service type
- [ ] Returns UUID — never integer ID
- [ ] Duplicate email returns 422 with field error
- [ ] Only service advisors can register technicians (403 for customers/technicians)

**Testing Checklist:**

- [ ] Feature test: Valid payload with password and specializations → 201, response has `uuid`, `first_name`, `last_name`, `email`, `dealership`, `specializations`
- [ ] Feature test: Missing `email` → 422 with `errors.email`
- [ ] Feature test: Duplicate email → 422 with `errors.email` "already taken"
- [ ] Feature test: Password mismatch → 422 with `errors.password`
- [ ] Feature test: Invalid dealership_uuid → 422 or 404
- [ ] Feature test: Empty specializations array → 422
- [ ] Feature test: Invalid service_type UUID in specializations → 422
- [ ] Feature test: Customer trying to register technician → 403
- [ ] Feature test: Technician can login with registered email/password
- [ ] Feature test: Technician user has role `technician`
- [ ] Unit test: `TechnicianService::register()` creates User, Technician, and specializations in transaction
- [ ] Unit test: Technician has `user_id` FK and belongs to User

---

## EPIC 4 — Vehicle Domain ✅ COMPLETE

> **Goal:** Customers can register and list vehicles.
> **Dependency:** EPIC 3 complete.
> **Estimate:** 1–2 days

---

### Story 4.1 — Register Vehicle

**As a** customer
**I want** to register a vehicle under my profile
**So that** I can book service appointments for it

**Acceptance Criteria:**

- [x] `POST /api/v1/customers/{uuid}/vehicles` creates vehicle, returns 201
- [x] Validates: vin (required, 17 chars alphanumeric), make, model (required string), year (required, integer 1900–2030), license_plate (optional)
- [x] VIN stored uppercase
- [x] Duplicate VIN → 422 with field error
- [x] Can only add vehicles to own customer record

**Testing Checklist:**

- [x] Feature test: Valid payload → 201, response has `uuid`, `vin`, `make`, `model`, `year`
- [x] Feature test: VIN `abc123...` stored as `ABC123...`
- [x] Feature test: VIN < 17 chars → 422
- [x] Feature test: Duplicate VIN → 422
- [x] Feature test: Adding vehicle to another customer's record → 403
- [x] Unit test: `VehicleService::addToCustomer()` associates correct customer_id

---

### Story 4.2 — List Customer Vehicles

**As a** customer
**I want** to list all my registered vehicles
**So that** I can select one when booking an appointment

**Acceptance Criteria:**

- [x] `GET /api/v1/customers/{uuid}/vehicles` returns 200 with array of VehicleResource
- [x] Sorted by year DESC
- [x] Customer can only list their own vehicles
- [x] Soft-deleted vehicles not returned

**Testing Checklist:**

- [x] Feature test: Customer with 3 vehicles → response contains 3 items sorted by year DESC
- [x] Feature test: Another customer's vehicles → 403
- [x] Feature test: Customer with no vehicles → 200 with empty `data: []`
- [x] Feature test: Soft-deleted vehicle not in response
- [x] Unit test: `VehicleService::listForCustomer()` excludes trashed records

---

## EPIC 5 — Availability Engine ✅ COMPLETE

> **Goal:** Query and cache available slots, bays, and technicians.
> **Dependency:** EPIC 2 complete.
> **Parallel:** Can run alongside EPIC 3 & 4.
> **Estimate:** 3 days (this is the most complex logic)

---

### Story 5.1 — Overlap Detection Logic

**As a** developer
**I want** a reliable overlap detection query
**So that** two appointments never share the same resource at the same time

**Acceptance Criteria:**

- [x] Overlap condition: `existing.start < new.end AND existing.end > new.start`
- [x] Only `pending`, `confirmed`, `in_progress` appointments block a slot (not `cancelled`, `completed`)
- [x] `AvailabilityService::isBayFree()` returns `true` when no conflicting appointment exists
- [x] `AvailabilityService::isTechnicianFree()` same logic for technicians

**Testing Checklist:**

- [x] Unit test: Exact same time window → overlap detected (blocked)
- [x] Unit test: New slot starts exactly when existing ends → NO overlap (allowed)
- [x] Unit test: New slot ends exactly when existing starts → NO overlap (allowed)
- [x] Unit test: Partial overlap (new starts mid-existing) → overlap detected
- [x] Unit test: Cancelled appointment in same window → NOT blocked
- [x] Unit test: Completed appointment in same window → NOT blocked
- [x] Unit test: Inactive technician with free slot → still returned as available

---

### Story 5.2 — Available Service Bays Query

**As a** service advisor
**I want** to query which service bays are free for a given time window
**So that** I can present valid bay options to the customer

**Acceptance Criteria:**

- [x] `GET /api/v1/availability/service-bays?dealership_uuid=&start_at=&end_at=`
- [x] Returns only `status=active` bays belonging to the specified dealership
- [x] Bays with conflicting confirmed/pending appointments in window excluded
- [x] Response: `{ data: [{ uuid, name, bay_type }] }`

**Testing Checklist:**

- [x] Feature test: 5 active bays, 2 have conflicts → response has 3 items
- [x] Feature test: All bays busy → `data: []`
- [x] Feature test: `maintenance` status bay never returned (even if no appointments)
- [x] Feature test: Missing `dealership_uuid` → 422
- [x] Feature test: `start_at` after `end_at` → 422
- [x] Feature test: Bay from different dealership not returned
- [x] Unit test: `AvailabilityService::getAvailableBays()` with mocked repo returns correct collection

---

### Story 5.3 — Available Technicians Query

**As a** service advisor
**I want** to query which qualified technicians are free for a given window
**So that** only appropriate techs are offered for the selected service type

**Acceptance Criteria:**

- [x] `GET /api/v1/availability/technicians?dealership_uuid=&service_type_uuid=&start_at=&end_at=`
- [x] Returns only `status=active` technicians at the specified dealership
- [x] Technician must have a `technician_specializations` row for the requested `service_type_id`
- [x] Technicians with conflicting appointments in window excluded
- [x] Response: `{ data: [{ uuid, full_name, specializations: [...] }] }`

**Testing Checklist:**

- [x] Feature test: 4 techs, 2 qualified for service type, 1 busy → returns 1
- [x] Feature test: No qualified technician → `data: []`
- [x] Feature test: `on_leave` technician not returned even if qualified
- [x] Feature test: Missing `service_type_uuid` → 422
- [x] Feature test: Technician from different dealership not returned
- [x] Unit test: Qualification check — technician without specialization not returned
- [x] Unit test: Cancelled appointment does not block technician

---

### Story 5.4 — Available Slots Endpoint with Redis Cache

**As a** customer
**I want** to see a list of available time windows for a given date
**So that** I can pick a convenient appointment time

**Acceptance Criteria:**

- [x] `GET /api/v1/availability/slots?dealership_uuid=&service_type_uuid=&date=`
- [x] Returns 30-minute interval slots from 08:00–18:00 UTC where at least 1 bay AND 1 qualified tech are free
- [x] Result is cached in Redis with TTL 60s, key: `slots:{dealership}:{service_type}:{date}`
- [x] Cache uses Laravel tags: `['availability', 'dealership:{uuid}']`
- [x] Response includes `slot_start`, `slot_end`, `available_technicians_count`, `available_bays_count`

**Testing Checklist:**

- [x] Feature test: Fresh date with no appointments → 20 slots returned (08:00–18:00 at 30min intervals for 60min service)
- [x] Feature test: After booking one slot → that slot has reduced counts (or removed if last resource)
- [x] Feature test: Missing `date` param → 422
- [x] Feature test: Invalid `date` format → 422
- [x] Integration test: First call queries DB; second identical call hits Redis (assert DB query count = 1 for both calls)
- [x] Integration test: After booking appointment → cache is flushed, next call re-queries DB
- [x] Unit test: `computeSlots()` generates correct number of intervals for a 60-min service over 10h window (= 19 possible slots at 30-min intervals, filtered by availability)

---

## EPIC 6 — Core Booking (The Heart of the System) 🔴 NOT STARTED

> **Goal:** Atomically book a confirmed appointment.
> **Dependency:** EPIC 2, EPIC 3, EPIC 4, EPIC 5 all complete.
> **Estimate:** 3–4 days

---

### Story 6.1 — Book Appointment (Creates Pending)

**As a** customer
**I want** to book a pending appointment
**So that** my vehicle service request is submitted and awaits dealership confirmation

**Acceptance Criteria:**

- [ ] `POST /api/v1/appointments` creates appointment with `status=pending` (not `confirmed`)
- [ ] Server re-validates bay AND technician availability inside a DB transaction with `lockForUpdate()`
- [ ] If bay or tech becomes unavailable between availability check and booking → 409 SlotUnavailable
- [ ] `scheduled_end_at` = `scheduled_start_at` + `estimated_duration_minutes` (computed server-side, never from client)
- [ ] Pending appointments block availability slots (included in overlap check)
- [ ] After successful booking, cache invalidated for `dealership:{uuid}` tag
- [ ] Returns 201 with full AppointmentResource (nested customer, vehicle, technician, bay, service_type)
- [ ] Appointment must be confirmed via `PATCH /appointments/{uuid}/confirm` before work can begin

**Testing Checklist:**

- [ ] Feature test: Valid booking payload → 201, all nested resources in response
- [ ] Feature test: Response `status` = `pending` (not `confirmed`)
- [ ] Feature test: Response `scheduled_end_at` = `start_at` + service duration (ignore any client-sent value)
- [ ] Feature test: Response contains `uuid`, never `id`
- [ ] Feature test: Concurrent booking of same slot (race condition) → only first succeeds, second gets 409
- [ ] Feature test: Bay already booked for that window → 409 RFC 7807
- [ ] Feature test: Technician already booked for that window → 409 RFC 7807
- [ ] Feature test: Pending appointment blocks availability (GET /availability/slots shows reduced count)
- [ ] Feature test: `customer_uuid` belongs to another customer → 403
- [ ] Feature test: `vehicle_uuid` not belonging to the customer → 422
- [ ] Feature test: Non-existent `service_type_uuid` → 404
- [ ] Unit test: `AppointmentService::book()` calls `isBayFree()` and `isTechnicianFree()` before inserting
- [ ] Unit test: `AppointmentService::book()` uses DB transaction (assert rollback on failure)
- [ ] Unit test: Cache invalidation called after successful booking
- [ ] Unit test: Overlap query includes `pending` status in WHERE clause

---

### Story 6.2 — Get Single Appointment

**As a** customer
**I want** to view my appointment details
**So that** I know when and where my service is

**Acceptance Criteria:**

- [ ] `GET /api/v1/appointments/{uuid}` returns full AppointmentResource
- [ ] Customer can only view their own appointments
- [ ] Service advisor can view any appointment
- [ ] Non-existent UUID → 404

**Testing Checklist:**

- [ ] Feature test: Customer views own appointment → 200 with full nested data
- [ ] Feature test: Customer views another customer's appointment → 403
- [ ] Feature test: Service advisor views any appointment → 200
- [ ] Feature test: Non-existent UUID → 404 RFC 7807
- [ ] Feature test: Soft-deleted appointment → 404
- [ ] Assert response shape: `uuid`, `status`, `scheduled_start_at`, `scheduled_end_at`, `customer.uuid`, `vehicle.uuid`, `technician.uuid`, `service_bay.uuid`, `service_type.name`

---

### Story 6.3 — List Appointments

**As a** customer or service advisor
**I want** to list appointments with filters
**So that** I can manage my schedule

**Acceptance Criteria:**

- [ ] `GET /api/v1/appointments` supports filters: `customer_uuid`, `status`, `from`, `to`
- [ ] Cursor-based pagination (`per_page` default 20, max 100)
- [ ] Customer sees only their own appointments (ignores `customer_uuid` filter)
- [ ] Service advisor sees all, can filter by `customer_uuid`
- [ ] Technician sees only appointments assigned to them
- [ ] Results ordered by `scheduled_start_at` DESC

**Testing Checklist:**

- [ ] Feature test: Customer with 5 appointments → returns 5
- [ ] Feature test: Customer tries `?customer_uuid=other` → still returns own appointments only
- [ ] Feature test: Service advisor with `?status=confirmed` → filtered list
- [ ] Feature test: Technician sees only own assigned appointments
- [ ] Feature test: `?from=2025-06-01&to=2025-06-30` → only June appointments
- [ ] Feature test: `per_page=2` with 5 records → `meta.next_cursor` present in response
- [ ] Feature test: `per_page=200` → capped at 100
- [ ] Feature test: No appointments → `{ data: [], meta: { next_cursor: null } }`
- [ ] Unit test: `AppointmentService::listForCustomer()` applies all filters correctly
- [ ] Unit test: `AppointmentService::listForTechnician()` filters by technician_id

---

### Story 6.4 — Confirm Pending Appointment (NEW)

**As a** service advisor or technician
**I want** to confirm a pending appointment
**So that** the appointment transitions to confirmed status and work can begin

**Acceptance Criteria:**

- [ ] `PATCH /api/v1/appointments/{uuid}/confirm` transitions `pending` → `confirmed`
- [ ] Service advisor can confirm any pending appointment
- [ ] Technician can only confirm pending appointments assigned to them (403 for others)
- [ ] Customer cannot confirm appointments (403)
- [ ] Cannot confirm appointment that is not in `pending` status → 422
- [ ] Cannot confirm `cancelled`, `completed`, `in_progress`, or already `confirmed` appointment → 422
- [ ] Returns 200 with updated AppointmentResource showing `status=confirmed`

**Testing Checklist:**

- [ ] Feature test: Service advisor confirms any pending appointment → 200, `status=confirmed`
- [ ] Feature test: Technician confirms own assigned pending appointment → 200, `status=confirmed`
- [ ] Feature test: Technician tries to confirm another technician's appointment → 403
- [ ] Feature test: Customer tries to confirm appointment → 403
- [ ] Feature test: Confirm already-confirmed appointment → 422 with error message
- [ ] Feature test: Confirm cancelled appointment → 422
- [ ] Feature test: Confirm completed appointment → 422
- [ ] Feature test: Non-existent appointment UUID → 404
- [ ] Unit test: `AppointmentService::confirm()` validates status is `pending`
- [ ] Unit test: `AppointmentService::confirm()` updates status to `confirmed`
- [ ] Unit test: Authorization logic checks role and technician assignment

---

### Story 6.5 — List Pending Appointments (NEW)

**As a** service advisor or technician
**I want** to list all pending appointments awaiting confirmation
**So that** I can review and confirm appointment requests

**Acceptance Criteria:**

- [ ] `GET /api/v1/appointments/pending` returns only appointments with `status=pending`
- [ ] Service advisor sees all pending appointments across all customers
- [ ] Technician sees only pending appointments assigned to them
- [ ] Customer cannot access this endpoint (403)
- [ ] Cursor-based pagination (`per_page` default 20, max 100)
- [ ] Results ordered by `scheduled_start_at` ASC (earliest first)

**Testing Checklist:**

- [ ] Feature test: Service advisor with 5 pending appointments → returns 5
- [ ] Feature test: Technician with 3 assigned pending appointments → returns 3
- [ ] Feature test: Technician does not see other technicians' pending appointments
- [ ] Feature test: Customer tries to access → 403
- [ ] Feature test: Only `pending` status returned (no `confirmed`, `cancelled`, etc.)
- [ ] Feature test: Results ordered by `scheduled_start_at` ASC
- [ ] Feature test: Pagination works correctly with cursor
- [ ] Feature test: No pending appointments → `{ data: [], meta: { next_cursor: null } }`
- [ ] Unit test: `AppointmentService::listPending()` filters by status and technician_id
- [ ] Unit test: Authorization logic checks role (service_advisor or technician only)

---

## EPIC 7 — Appointment Lifecycle 🔴 NOT STARTED

> **Goal:** Cancel and reschedule appointments safely.
> **Dependency:** EPIC 6 complete.
> **Estimate:** 2 days

---

### Story 7.1 — Cancel Appointment

**As a** customer or service advisor
**I want** to cancel an appointment
**So that** the time slot is freed for other customers

**Acceptance Criteria:**

- [ ] `PATCH /api/v1/appointments/{uuid}/cancel` with `{ reason: string }`
- [ ] Status transitions to `cancelled`
- [ ] Reason appended to `notes` field
- [ ] Cannot cancel `completed` or already `cancelled` appointment → 422
- [ ] Cache invalidated for that dealership after cancellation
- [ ] Customer can only cancel their own appointment
- [ ] Service advisor can cancel any appointment

**Testing Checklist:**

- [ ] Feature test: Cancel confirmed appointment → 200, `status=cancelled`
- [ ] Feature test: Cancel pending appointment → 200, `status=cancelled`
- [ ] Feature test: Cancel already-cancelled appointment → 422
- [ ] Feature test: Cancel completed appointment → 422
- [ ] Feature test: Customer cancels another customer's appointment → 403
- [ ] Feature test: Service advisor cancels any appointment → 200
- [ ] Feature test: Reason is stored in `notes` field
- [ ] Feature test: After cancellation, `GET /availability/slots` for that window now has +1 count
- [ ] Unit test: `AppointmentService::cancel()` calls `availability->invalidate()`
- [ ] Unit test: `AppointmentStatus::COMPLETED->isTerminal()` = true

---

### Story 7.2 — Reschedule Appointment

**As a** customer or service advisor
**I want** to move an appointment to a different time
**So that** the service can happen at a more convenient time

**Acceptance Criteria:**

- [ ] `PATCH /api/v1/appointments/{uuid}/reschedule` with `{ technician_uuid, service_bay_uuid, scheduled_start_at }`
- [ ] Performs full re-availability check (same atomic logic as booking)
- [ ] If conflict → 409
- [ ] Service duration stays the same (from existing `service_type`)
- [ ] Status stays `confirmed`
- [ ] Old slot freed, new slot locked

**Testing Checklist:**

- [ ] Feature test: Valid reschedule → 200, new `scheduled_start_at` in response
- [ ] Feature test: `scheduled_end_at` recomputed server-side (= new start + duration)
- [ ] Feature test: Reschedule to conflicting slot → 409 RFC 7807
- [ ] Feature test: New technician not qualified for service type → 422 or 409
- [ ] Feature test: Old slot is now free after reschedule (availability returns it)
- [ ] Feature test: Cancel `completed` appointment, then reschedule → 422 (cannot reschedule terminal)
- [ ] Feature test: Customer reschedules another customer's appointment → 403
- [ ] Unit test: `AppointmentService::reschedule()` uses `lockForUpdate()` on new bay and tech
- [ ] Unit test: Cache invalidated for dealership after reschedule

---

## EPIC 8 — OpenAPI Documentation & Test Harness 🔴 NOT STARTED

> **Goal:** Complete OpenAPI spec live in Swagger UI + cURL examples.
> **Dependency:** EPIC 6 + EPIC 7 complete (all endpoints stable).
> **Estimate:** 1–2 days

---

### Story 8.1 — Complete OpenAPI 3.1 Specification

**As a** developer or QA engineer
**I want** a Swagger UI served at `/api/docs` with all endpoints documented
**So that** I can test the API without writing code

**Acceptance Criteria:**

- [ ] All 14 endpoints documented with request schema, response schema, and error cases
- [ ] All request bodies have `required` fields and `type` constraints
- [ ] `BearerAuth` security scheme applied to all protected routes
- [ ] 201, 200, 409, 422, 403, 404 response schemas documented
- [ ] Accessible at `http://localhost:8080` via Swagger UI container

**Testing Checklist:**

- [ ] Open `http://localhost:8080` → Swagger UI loads with all endpoint groups
- [ ] Execute `GET /health` from Swagger → 200
- [ ] Execute `POST /customers` from Swagger with valid body → 201
- [ ] Execute `POST /appointments` with missing field from Swagger → 422
- [ ] All endpoints show correct HTTP methods and paths
- [ ] Request examples pre-filled with realistic UUIDs and datetimes

---

### Story 8.2 — End-to-End cURL Test Script

**As a** developer
**I want** a `test_e2e.sh` script that demonstrates the full happy path
**So that** the API can be smoke-tested in one command

**Acceptance Criteria:**

- [ ] Script registers a customer → registers a vehicle → checks slots → picks slot → books → cancels
- [ ] Each step prints the UUID returned and uses it in the next step
- [ ] Script exits with code 0 on success, non-zero on any failure
- [ ] Documented in README under "Quick Smoke Test"

**Testing Checklist:**

- [ ] `make up && make migrate-fresh` then `bash test_e2e.sh` → exits 0
- [ ] Script output shows: customer UUID, vehicle UUID, slot, appointment UUID, cancellation confirmation
- [ ] Deliberately break one step (bad UUID) → script exits non-zero

---

## EPIC 9 — Hardening & Observability 🔴 NOT STARTED

> **Goal:** Performance verified, security audited, logging structured.
> **Dependency:** EPIC 8 complete.
> **Estimate:** 2 days

---

### Story 9.1 — Query Performance Audit

**As a** tech lead
**I want** to verify all critical queries use indexes
**So that** performance holds under real load

**Acceptance Criteria:**

- [ ] `EXPLAIN` on availability overlap query confirms use of `idx_bay_window`
- [ ] `EXPLAIN` on availability overlap query for technicians confirms `idx_tech_window`
- [ ] `EXPLAIN` on appointment list query confirms `idx_customer_status`
- [ ] No `type: ALL` (full table scan) on any query with > 1000 rows

**Testing Checklist:**

- [ ] Run: `EXPLAIN SELECT * FROM appointments WHERE service_bay_id = ? AND scheduled_start_at < ? AND scheduled_end_at > ?` → type = `ref`
- [ ] Seed 10,000 appointments, re-run EXPLAIN → confirm no regression
- [ ] Assert availability slot query time < 100ms with 1,000 appointments in DB
- [ ] Assert `GET /availability/slots` response time < 150ms (warm cache), < 500ms (cold)

---

### Story 9.2 — Structured Logging

**As a** DevOps engineer
**I want** structured JSON logs for all appointment events
**So that** I can search and alert on booking activity in production

**Acceptance Criteria:**

- [ ] `appointment.created` logged with: `appointment_uuid`, `customer_uuid`, `dealership_uuid`, `service_type`, `duration_ms`
- [ ] `appointment.cancelled` logged with reason
- [ ] `appointment.rescheduled` logged with old/new start times
- [ ] `slot.conflict` logged when 409 is returned
- [ ] Log level: `info` for lifecycle events, `warning` for conflicts, `error` for exceptions

**Testing Checklist:**

- [ ] Feature test: Book appointment → assert `appointment.created` event in log output
- [ ] Feature test: 409 response → assert `slot.conflict` warning logged
- [ ] Assert log output is valid JSON (parse with `json_decode`)
- [ ] Assert no sensitive data in logs (no passwords, no full card numbers)

---

### Story 9.3 — Security Audit

**As a** tech lead
**I want** to verify all security rules are enforced
**So that** no OWASP Top 10 vulnerabilities exist in the API

**Acceptance Criteria:**

- [ ] All Eloquent models use `$guarded = []` with explicit `$fillable` list (no mass-assignment via unguarded)
- [ ] No integer IDs exposed in any API response
- [ ] Rate limit smoke test: 11 requests to `POST /appointments` → 11th returns 429
- [ ] All FormRequests implement `authorize()` method (not just return `true`)

**Testing Checklist:**

- [ ] Unit test: `Appointment::create(['id' => 999, ...])` — `id` is not fillable, not overridden
- [ ] Feature test: Check every list/show response → assert no `id` field in JSON
- [ ] Feature test: 11x `POST /appointments` from same token in < 60s → 429 on 11th
- [ ] Feature test: `StoreAppointmentRequest::authorize()` returns false for wrong user → 403
- [ ] Static analysis: `php artisan make:policy` generated for Appointment model

---

## Summary: Dependency Table

| Epic   | Title                     | Depends On   | Parallel With  | Priority    | Status         |
| ------ | ------------------------- | ------------ | -------------- | ----------- | -------------- |
| EPIC 1 | Foundation                | —            | —              | 🔴 Critical | ✅ Complete    |
| EPIC 2 | Database Schema           | EPIC 1       | —              | 🔴 Critical | ✅ Complete    |
| EPIC 3 | Customer Domain           | EPIC 2       | EPIC 5         | 🟠 High     | ✅ Complete    |
| EPIC 4 | Vehicle Domain            | EPIC 3       | EPIC 5         | 🟠 High     | ✅ Complete    |
| EPIC 5 | Availability Engine       | EPIC 2       | EPIC 3, EPIC 4 | 🔴 Critical | ✅ Complete    |
| EPIC 6 | Core Booking              | EPIC 2+3+4+5 | —              | 🔴 Critical | 🔴 Not Started |
| EPIC 7 | Appointment Lifecycle     | EPIC 6       | —              | 🟠 High     | 🔴 Not Started |
| EPIC 8 | OpenAPI & Test Harness    | EPIC 6+7     | —              | 🟡 Medium   | 🔴 Not Started |
| EPIC 9 | Hardening & Observability | EPIC 8       | —              | 🟡 Medium   | 🔴 Not Started |

## Story Count Summary

| Epic      | Stories        | Total Test Cases   |
| --------- | -------------- | ------------------ |
| EPIC 1    | 5              | 24                 |
| EPIC 2    | 6              | 28                 |
| EPIC 3    | 2              | 14                 |
| EPIC 4    | 2              | 10                 |
| EPIC 5    | 4              | 28                 |
| EPIC 6    | 3              | 30                 |
| EPIC 7    | 2              | 18                 |
| EPIC 8    | 2              | 10                 |
| EPIC 9    | 3              | 14                 |
| **Total** | **29 stories** | **176 test cases** |
