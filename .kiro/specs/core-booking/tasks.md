# Tasks — Epic 6: Core Booking

## Story 6.1 — Book Appointment (Creates Pending)

- [x] Fix `AppointmentService::book()`: change status from `CONFIRMED` to `PENDING`
- [x] Update `test_booking_status_is_confirmed` → assert `pending`
- [x] Update `test_service_advisor_filters_by_status` → filter by `pending`

## Story 6.2 — Get Single Appointment
> Already implemented and tested. No action needed.

## Story 6.3 — List Appointments

- [x] Add `technician` relationship to `User` model (`hasOne(Technician::class)`)
- [x] Extend `AppointmentService::listForCustomer()` to accept `?int $technicianId` parameter
- [x] Update `AppointmentController::index()` to pass `technicianId` for technician users
- [x] Add feature test: technician sees only own assigned appointments
- [x] Add feature test: technician cannot see other technicians' appointments

## Story 6.4 — Confirm Pending Appointment

- [x] Add `AppointmentService::confirm(Appointment $appointment): Appointment`
- [x] Add `AppointmentController::confirm(string $uuid): JsonResponse`
- [x] Register route: `PATCH /api/v1/appointments/{uuid}/confirm`
- [x] Add `InvalidArgumentException` → 422 handler in `bootstrap/app.php`
- [x] Create `tests/Feature/Appointment/ConfirmAppointmentTest.php` (8 tests)

## Story 6.5 — List Pending Appointments

- [x] Add `AppointmentService::listPending(?int $technicianId, array $filters): CursorPaginator`
- [x] Add `AppointmentController::pending(ListAppointmentsRequest $request): JsonResponse`
- [x] Register route: `GET /api/v1/appointments/pending` (before `/{uuid}`)
- [x] Create `tests/Feature/Appointment/PendingAppointmentsTest.php` (8 tests)

## Cancel & Reschedule Controller

- [x] Create `app/Http/Requests/Appointment/CancelAppointmentRequest.php`
- [x] Create `app/Http/Requests/Appointment/RescheduleAppointmentRequest.php`
- [x] Add `AppointmentController::cancel(CancelAppointmentRequest $request, string $uuid): JsonResponse`
- [x] Add `AppointmentController::reschedule(RescheduleAppointmentRequest $request, string $uuid): JsonResponse`
- [x] Add terminal status guard in `AppointmentService::reschedule()`
