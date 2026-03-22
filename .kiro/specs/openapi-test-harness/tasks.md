# Tasks — Epic 8: OpenAPI Documentation & Test Harness

## Story 8.0 — Fix List Appointments & Pre-existing Test Failures ✅ COMPLETE

Root causes identified and fixed:

### Bug 1: `user_id` linkage never set in test fixtures

- All tests used `User::factory()->create(['uuid' => $customer->uuid])` — matching UUIDs but not the `HasOne` relationship
- Authorization checks (`$user->customer?->uuid`) always returned `null` → 403
- **Fix**: All test setups changed to `User::factory()->create(['role' => ...])` first, then `Customer::factory()->create(['user_id' => $user->id])`
- Files fixed: `AppointmentApiTest`, `PendingAppointmentsTest`, `ConfirmAppointmentTest`, `CancelAppointmentTest`, `AppointmentLifecycleIntegrationTest`, `CustomerApiTest`, `VehicleApiTest`

### Bug 2: SQLite CHECK constraint rejected `technician` role

- Base migration defined `role ENUM('customer', 'service_advisor')` — SQLite enforces this as a CHECK constraint
- The fix migration skipped SQLite entirely
- **Fix**: Migration now recreates the `users` table with updated CHECK constraint on SQLite
- File fixed: `2026_03_22_145447_add_technician_role_to_users_table.php`

### Bug 3: `AppointmentService::find()` used `withTrashed()`

- `GET /appointments/{uuid}` returned 200 for soft-deleted (cancelled) appointments
- **Fix**: `find()` excludes trashed; new `findWithTrashed()` used by `cancel()` and `reschedule()` controllers to return proper 422 for terminal states
- File fixed: `AppointmentService`, `AppointmentController`

### Bug 4: `AppointmentService::reschedule()` reset status to `PENDING`

- Rescheduling a `confirmed` appointment incorrectly reset it to `pending`
- **Fix**: Removed `status` from the `reschedule()` update — status is preserved
- File fixed: `AppointmentService`

### Bug 5: `CustomerServiceTest` called `register()` without `password`

- **Fix**: Added `'password' => 'password123'` to test data
- File fixed: `CustomerServiceTest`

### Bug 6: `UserFactory` missing `technician()` state

- **Fix**: Added `technician()` state to `UserFactory`
- File fixed: `UserFactory`

**Result**: 180 tests passing, 0 failing, 5 skipped

---

## Story 8.1 — Complete OpenAPI 3.1 Specification

### Gap: Missing `PATCH /appointments/{uuid}/confirm`

- [x] Append path block to `docs/openapi.yaml` for `PATCH /appointments/{uuid}/confirm`
    - operationId: `confirmAppointment`
    - tags: `[Appointments]`
    - security: `[BearerAuth]`
    - parameters: `uuid` path param (same pattern as cancel/reschedule)
    - requestBody: none
    - responses:
        - `200`: AppointmentResource schema (status becomes `confirmed`)
        - `403`: ProblemDetails — customer role or technician not assigned to this appointment
        - `404`: ProblemDetails — appointment not found
        - `422`: ProblemDetails — appointment not in `pending` state

### Gap: Missing `GET /appointments/pending`

- [x] Append path block to `docs/openapi.yaml` for `GET /appointments/pending`
    - operationId: `listPendingAppointments`
    - tags: `[Appointments]`
    - security: `[BearerAuth]`
    - query parameters:
        - `dealership_uuid` (required, string, format: uuid)
        - `cursor` (optional, string)
        - `per_page` (optional, integer, default: 15, max: 50)
    - responses:
        - `200`: cursor-paginated list of AppointmentResource
        - `403`: ProblemDetails — customer role cannot access

### Gap: Missing `POST /technicians`

- [x] Append path block to `docs/openapi.yaml` for `POST /technicians`
    - operationId: `registerTechnician`
    - tags: `[Technicians]`
    - security: `[BearerAuth]`
    - requestBody (required):
        - `name` (string, required)
        - `email` (string, format: email, required)
        - `password` (string, min: 8, required)
        - `dealership_uuid` (string, format: uuid, required)
        - `specialization_uuids` (array of uuid strings, required, min: 1)
    - responses:
        - `201`: TechnicianResource schema
        - `403`: ProblemDetails — non-service_advisor role
        - `422`: ProblemDetails — validation errors (duplicate email, invalid UUIDs)

### Verification

- [x] Restart Swagger UI container (`docker compose restart swagger`) and open `http://localhost:8080`
- [x] Confirm all 20 endpoints appear in Swagger UI (count path+method combinations)
- [x] Execute `GET /health` from Swagger UI → 200
- [x] Execute `POST /customers` from Swagger UI with valid body → 201
- [x] Execute `POST /appointments` from Swagger UI with missing field → 422
- [x] Confirm `PATCH /appointments/{uuid}/confirm` appears with correct request/response schema
- [x] Confirm `GET /appointments/pending` appears with query params documented
- [x] Confirm `POST /technicians` appears with `specialization_uuids` array documented

---

## Story 8.2 — End-to-End cURL Test Script

### Script: `test_e2e.sh`

- [ ] Create `test_e2e.sh` at project root with `chmod +x`
- [ ] Add `set -euo pipefail` and `BASE_URL` variable (default: `http://localhost:8000/api/v1`)
- [ ] Implement `assert_status` helper: compares expected vs actual HTTP code, prints pass/fail, exits 1 on mismatch
- [ ] Implement `extract` helper: runs `jq -r` on a JSON string, exits 1 if result is `null`
- [ ] Step 1 — Register customer: `POST /customers` with generated email/password → extract `customer_uuid`
- [ ] Step 2 — Login: `POST /login` → extract `token`
- [ ] Step 3 — Register vehicle: `POST /customers/{customer_uuid}/vehicles` → extract `vehicle_uuid`
- [ ] Step 4 — Fetch seeded dealership UUID and service type UUID via `GET /availability/slots` query params (use known seeded values from `DatabaseSeeder`)
- [ ] Step 5 — Get available slot: `GET /availability/slots?dealership_uuid=...&service_type_uuid=...&date=<tomorrow>` → extract first `slot_start`
- [ ] Step 6 — Get technician: `GET /availability/technicians?dealership_uuid=...&service_type_uuid=...&start_at=...&end_at=...` → extract `technician_uuid`
- [ ] Step 7 — Get service bay: `GET /availability/service-bays?dealership_uuid=...&start_at=...&end_at=...` → extract `service_bay_uuid`
- [ ] Step 8 — Book appointment: `POST /appointments` → extract `appointment_uuid`
- [ ] Step 9 — Cancel appointment: `PATCH /appointments/{appointment_uuid}/cancel` → assert 200
- [ ] Print final summary: "✓ All steps passed" or "✗ Failed at step N"
- [ ] Script exits 0 on success, 1 on any failure

### README Update

- [ ] Add `## Quick Smoke Test` section to `README.md` with:
    ```bash
    make up && make migrate-fresh
    bash test_e2e.sh
    ```
    and a note that `jq` must be installed locally (or run via `make shell`)

### Verification

- [ ] `make up && make migrate-fresh && bash test_e2e.sh` → exits 0
- [ ] Script output shows each UUID extracted and each step marked ✓
- [ ] Manually break step 8 (pass invalid `service_bay_uuid`) → script exits 1 with ✗ message
