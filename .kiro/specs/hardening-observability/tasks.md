# Epic 9 — Hardening & Observability: Implementation Tasks

## Story 9.1 — Query Performance Audit

- [ ] **Task 9.1.1** — Create `app/Console/Commands/AuditQueryPerformanceCommand.php`
  - Artisan command `audit:query-performance`
  - Runs `DB::select("EXPLAIN ...")` for each of the 4 critical queries
  - Outputs a table: query name | index used | scan type | pass/fail
  - Exits non-zero if any query shows `type = ALL`

- [ ] **Task 9.1.2** — Create `tests/Feature/Performance/QueryPerformanceTest.php`
  - Seeds 10,000 appointments via factory
  - Runs the overlap query for bays and technicians, asserts `type != ALL`
  - Asserts `GET /api/v1/availability/slots` cold response < 500ms
  - Asserts `GET /api/v1/availability/slots` warm (cached) response < 150ms

---

## Story 9.2 — Structured Logging

- [ ] **Task 9.2.1** — Add `appointments` log channel to `config/logging.php`
  - Driver: `daily`, path: `storage/logs/appointments.log`
  - Formatter: `Monolog\Formatter\JsonFormatter::class`
  - TTL: 30 days

- [ ] **Task 9.2.2** — Create `app/Services/Domain/Scheduling/AppointmentLogger.php`
  - Methods: `created()`, `confirmed()`, `cancelled()`, `rescheduled()`, `slotConflict()`
  - Each method logs to `Log::channel('appointments')`
  - `created()` accepts `Appointment` + `float $durationMs`
  - `cancelled()` accepts `Appointment` + `string $reason`
  - `rescheduled()` accepts `Appointment` + `string $oldStart` + `string $newStart`
  - `slotConflict()` accepts `string $dealershipUuid`, `string $serviceTypeUuid`, `string $requestedStart`, `string $conflictType`

- [ ] **Task 9.2.3** — Inject `AppointmentLogger` into `AppointmentService`
  - Add to constructor: `private AppointmentLogger $logger`
  - In `book()`: capture `$startTime = microtime(true)` before transaction, call `$this->logger->created($appointment, (microtime(true) - $startTime) * 1000)` after commit
  - In `confirm()`: call `$this->logger->confirmed($appointment)` after update
  - In `cancel()`: call `$this->logger->cancelled($appointment, $reason)` after update
  - In `reschedule()`: capture old start before update, call `$this->logger->rescheduled($appointment, $oldStart, $newStart)` after commit

- [ ] **Task 9.2.4** — Log `slot.conflict` in `bootstrap/app.php`
  - In the `SlotUnavailableException` renderer, resolve `AppointmentLogger` from the container and call `slotConflict()`
  - Extract `dealership_uuid` and `service_type_uuid` from the request

- [ ] **Task 9.2.5** — Create `tests/Feature/Logging/AppointmentLoggingTest.php`
  - Uses `Log::fake()` or `Log::spy()` to assert log calls
  - Test: book appointment → assert `appointment.created` logged with correct context
  - Test: confirm appointment → assert `appointment.confirmed` logged
  - Test: cancel appointment → assert `appointment.cancelled` logged with reason
  - Test: reschedule → assert `appointment.rescheduled` with old/new start
  - Test: book conflicting slot → assert `slot.conflict` warning logged
  - Test: assert no password or token fields in any log context

---

## Story 9.3 — Security Audit

- [ ] **Task 9.3.1** — Create `app/Policies/AppointmentPolicy.php`
  - `view(User $user, Appointment $appointment)`: customer owns it OR service_advisor
  - `confirm(User $user, Appointment $appointment)`: service_advisor OR technician assigned to it
  - `cancel(User $user, Appointment $appointment)`: customer owns it OR service_advisor
  - `reschedule(User $user, Appointment $appointment)`: customer owns it OR service_advisor

- [ ] **Task 9.3.2** — Register policy in `app/Providers/AppServiceProvider.php`
  - Add `Gate::policy(Appointment::class, AppointmentPolicy::class)`

- [ ] **Task 9.3.3** — Replace inline role checks in `AppointmentController` with `$this->authorize()`
  - `show`: `$this->authorize('view', $appointment)`
  - `confirm`: `$this->authorize('confirm', $appointment)`
  - `cancel`: `$this->authorize('cancel', $appointment)`
  - `reschedule`: `$this->authorize('reschedule', $appointment)`

- [ ] **Task 9.3.4** — Create `tests/Unit/Security/MassAssignmentTest.php`
  - Assert `Appointment::create(['id' => 999, ...])` — `id` is not overridden
  - Assert `Customer::create(['id' => 999, ...])` — same
  - Assert `uuid` is auto-generated (not settable via mass assignment)

- [ ] **Task 9.3.5** — Create `tests/Feature/Security/SecurityAuditTest.php`
  - Assert no `id` field in `GET /api/v1/appointments/{uuid}` response
  - Assert no `id` field in `GET /api/v1/customers/{uuid}` response
  - Assert no `id` field in `GET /api/v1/customers/{uuid}/vehicles` response
  - Assert 11th `POST /api/v1/appointments` within 1 minute returns 429
  - Assert `StoreAppointmentRequest::authorize()` returns false for wrong customer → 403
