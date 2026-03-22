# Tasks — Epic 7: Appointment Lifecycle

## Story 7.1 — Cancel Appointment

### Implementation Status

✅ Controller method exists: `AppointmentController::cancel()`
✅ Service method exists: `AppointmentService::cancel()`
✅ Form request exists: `CancelAppointmentRequest`
✅ Route registered: `PATCH /api/v1/appointments/{uuid}/cancel`

### Testing Tasks

- [x] Create `tests/Feature/Appointment/CancelAppointmentTest.php`
- [x] Test: Customer cancels own confirmed appointment → 200, status=cancelled
- [x] Test: Customer cancels own pending appointment → 200, status=cancelled
- [x] Test: Service advisor cancels any appointment → 200, status=cancelled
- [x] Test: Cancellation reason appended to notes field
- [x] Test: Cancel already-cancelled appointment → 422 with error message
- [x] Test: Cancel completed appointment → 422 with error message
- [x] Test: Customer tries to cancel another customer's appointment → 403
- [x] Test: After cancellation, GET /availability/slots shows increased availability
- [x] Test: Cache invalidated after cancellation (dealership tag)
- [x] Test: Non-existent appointment UUID → 404

## Story 7.2 — Reschedule Appointment

### Implementation Status

✅ Controller method exists: `AppointmentController::reschedule()`
✅ Service method exists: `AppointmentService::reschedule()`
✅ Form request exists: `RescheduleAppointmentRequest`
✅ Route registered: `PATCH /api/v1/appointments/{uuid}/reschedule`

### Testing Tasks

- [x] Create `tests/Feature/Appointment/RescheduleAppointmentTest.php`
- [x] Test: Valid reschedule → 200, new scheduled_start_at in response
- [x] Test: scheduled_end_at recomputed server-side (= new start + duration)
- [x] Test: Reschedule to conflicting bay slot → 409 SlotUnavailableException
- [x] Test: Reschedule to conflicting technician slot → 409 SlotUnavailableException
- [x] Test: New technician not qualified for service type → 422 or 409
- [x] Test: Old slot is freed after reschedule (availability query returns it)
- [x] Test: Reschedule cancelled appointment → 422 (cannot reschedule terminal)
- [x] Test: Reschedule completed appointment → 422 (cannot reschedule terminal)
- [x] Test: Customer reschedules another customer's appointment → 403
- [x] Test: Service advisor can reschedule any appointment → 200
- [x] Test: Status remains confirmed after reschedule
- [x] Test: Cache invalidated after reschedule (dealership tag)
- [x] Test: Concurrent reschedule race condition → only first succeeds

## Validation & Edge Cases

- [x] Test: Missing required fields in cancel request → 422
- [x] Test: Missing required fields in reschedule request → 422
- [x] Test: Invalid UUID format → 404
- [x] Test: Reschedule with start_at in the past → 422
- [x] Test: Reschedule with invalid technician_uuid → 404
- [x] Test: Reschedule with invalid service_bay_uuid → 404

## Integration Tests

- [x] Test: Full lifecycle: book → confirm → reschedule → cancel
- [x] Test: Verify appointment soft-delete behavior with cancelled appointments
- [x] Test: Verify RFC 7807 error format for all error responses
