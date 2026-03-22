# Epic 6 — Core Booking: Low-Level Design

## Current State Audit

### Already Implemented (passing tests)

| Component | Status | Notes |
|---|---|---|
| `AppointmentService::book()` | ✅ exists | **Bug: creates `confirmed`, must be `pending`** |
| `AppointmentService::cancel()` | ✅ exists | No controller method yet |
| `AppointmentService::reschedule()` | ✅ exists | No controller method yet |
| `AppointmentService::find()` | ✅ exists | |
| `AppointmentService::listForCustomer()` | ✅ exists | Missing technician-scoped filtering |
| `AppointmentController::store()` | ✅ exists | Vehicle ownership check is in controller (should move to request) |
| `AppointmentController::show()` | ✅ exists | |
| `AppointmentController::index()` | ✅ exists | |
| `StoreAppointmentRequest` | ✅ exists | |
| `ListAppointmentsRequest` | ✅ exists | |
| `AppointmentResource` | ✅ exists | |
| Routes: POST, GET /{uuid}, GET / | ✅ exists | |
| Routes: PATCH /{uuid}/cancel, PATCH /{uuid}/reschedule | ✅ registered | No controller methods |
| Tests: stories 6.1, 6.2, 6.3 | ✅ 22 passing | |

### Missing (stories 6.4, 6.5 + gaps)

| Component | Story | Action |
|---|---|---|
| `book()` creates `pending` not `confirmed` | 6.1 | Fix one-line bug |
| `AppointmentController::cancel()` | 6.1/7.1 | Add method |
| `AppointmentController::reschedule()` | 6.1/7.2 | Add method |
| `CancelAppointmentRequest` | 7.1 | Create |
| `RescheduleAppointmentRequest` | 7.2 | Create |
| `AppointmentService::confirm()` | 6.4 | Add method |
| `AppointmentController::confirm()` | 6.4 | Add method |
| Route: `PATCH /{uuid}/confirm` | 6.4 | Register |
| `AppointmentService::listPending()` | 6.5 | Add method |
| `AppointmentController::pending()` | 6.5 | Add method |
| Route: `GET /appointments/pending` | 6.5 | Register (before `/{uuid}`) |
| Technician-scoped list in `listForCustomer()` | 6.3/6.5 | Extend method |
| Tests: story 6.4 | 6.4 | Create |
| Tests: story 6.5 | 6.5 | Create |
| Tests: cancel + reschedule controller | 7.1/7.2 | Create |

---

## Story 6.1 Fix — `book()` Must Create `pending`

**File:** `app/Services/Domain/Scheduling/AppointmentService.php`

Change:
```php
'status' => AppointmentStatus::CONFIRMED->value,
```
To:
```php
'status' => AppointmentStatus::PENDING->value,
```

The backlog requires new bookings start as `pending`. The existing test `test_booking_status_is_confirmed` must be updated to assert `pending`.

---

## Story 6.4 — Confirm Appointment

### Service Method

**File:** `app/Services/Domain/Scheduling/AppointmentService.php`

```php
public function confirm(Appointment $appointment): Appointment
{
    if ($appointment->status !== AppointmentStatus::PENDING) {
        throw new \InvalidArgumentException(
            "Only pending appointments can be confirmed. Current status: {$appointment->status->value}"
        );
    }

    $appointment->update(['status' => AppointmentStatus::CONFIRMED->value]);

    return $appointment->fresh();
}
```

### Controller Method

**File:** `app/Http/Controllers/Api/V1/AppointmentController.php`

```php
public function confirm(string $uuid): JsonResponse
{
    $appointment = $this->service->find($uuid);
    $user = request()->user();

    // Technician can only confirm their own assigned appointments
    if ($user->isTechnician()) {
        $technicianUser = $user->technician;
        if (! $technicianUser || $appointment->technician_id !== $technicianUser->id) {
            abort(403);
        }
    } elseif ($user->isCustomer()) {
        abort(403);
    }

    return (new AppointmentResource($this->service->confirm($appointment)))->response();
}
```

### Route

```php
Route::patch('/{uuid}/confirm', [AppointmentController::class, 'confirm'])->name('confirm');
```

### Authorization Logic

| Role | Can confirm | Condition |
|---|---|---|
| `service_advisor` | ✅ any pending | — |
| `technician` | ✅ own assigned pending only | `appointment.technician_id == user.technician.id` |
| `customer` | ❌ | 403 always |

---

## Story 6.5 — List Pending Appointments

### Service Method

**File:** `app/Services/Domain/Scheduling/AppointmentService.php`

```php
public function listPending(?int $technicianId, array $filters = []): CursorPaginator
{
    return Appointment::where('status', AppointmentStatus::PENDING)
        ->when($technicianId, fn ($q) => $q->where('technician_id', $technicianId))
        ->with(['customer', 'vehicle', 'serviceType', 'technician', 'serviceBay'])
        ->orderBy('scheduled_start_at', 'asc')
        ->cursorPaginate($filters['per_page'] ?? 20);
}
```

### Controller Method

**File:** `app/Http/Controllers/Api/V1/AppointmentController.php`

```php
public function pending(ListAppointmentsRequest $request): JsonResponse
{
    $user = $request->user();

    if ($user->isCustomer()) {
        abort(403);
    }

    $technicianId = $user->isTechnician() ? $user->technician?->id : null;
    $perPage = min($request->per_page ?? 20, 100);

    $paginator = $this->service->listPending($technicianId, ['per_page' => $perPage]);

    return response()->json([
        'data' => AppointmentResource::collection($paginator->items()),
        'meta' => [
            'next_cursor' => $paginator->nextCursor()?->encode(),
            'prev_cursor' => $paginator->previousCursor()?->encode(),
        ],
    ]);
}
```

### Route

Must be registered **before** `/{uuid}` to avoid route collision:

```php
Route::get('/pending', [AppointmentController::class, 'pending'])->name('pending');
Route::get('/{uuid}', [AppointmentController::class, 'show'])->name('show');
```

---

## Cancel & Reschedule Controller Methods

These routes are already registered but the controller methods are missing.

### `CancelAppointmentRequest`

```php
public function authorize(): bool
{
    return $this->user() !== null; // ownership checked in controller
}

public function rules(): array
{
    return [
        'reason' => ['required', 'string', 'max:500'],
    ];
}
```

### `RescheduleAppointmentRequest`

```php
public function rules(): array
{
    return [
        'technician_uuid'    => ['required', 'string', 'exists:technicians,uuid'],
        'service_bay_uuid'   => ['required', 'string', 'exists:service_bays,uuid'],
        'scheduled_start_at' => ['required', 'date', 'after_or_equal:now'],
    ];
}
```

### Controller Methods

```php
public function cancel(CancelAppointmentRequest $request, string $uuid): JsonResponse
{
    $appointment = $this->service->find($uuid);
    $user = $request->user();

    if ($user->isCustomer() && $appointment->customer->uuid !== $user->uuid) {
        abort(403);
    }

    return (new AppointmentResource(
        $this->service->cancel($appointment, $request->validated('reason'))
    ))->response();
}

public function reschedule(RescheduleAppointmentRequest $request, string $uuid): JsonResponse
{
    $appointment = $this->service->find($uuid);
    $user = $request->user();

    if ($user->isCustomer() && $appointment->customer->uuid !== $user->uuid) {
        abort(403);
    }

    return (new AppointmentResource(
        $this->service->reschedule($appointment, $request->validated())
    ))->response();
}
```

---

## `listForCustomer()` — Technician Scoping

The current implementation ignores technician role. Extend to scope by `technician_id` when the user is a technician:

**In `AppointmentController::index()`:**

```php
$technicianId = $user->isTechnician() ? $user->technician?->id : null;
$paginator = $this->service->listForCustomer($customerUuid, $technicianId, $filters);
```

**In `AppointmentService::listForCustomer()`:**

```php
public function listForCustomer(?string $customerUuid, ?int $technicianId = null, array $filters = []): CursorPaginator
{
    return Appointment::when($customerUuid, fn ($q) => $q->whereHas('customer', fn ($q) => $q->where('uuid', $customerUuid)))
        ->when($technicianId, fn ($q) => $q->where('technician_id', $technicianId))
        // ... rest unchanged
}
```

---

## User → Technician Relationship

The `confirm()` and `pending()` methods need `$user->technician`. Add to `User` model:

```php
public function technician(): HasOne
{
    return $this->hasOne(Technician::class);
}
```

---

## `cancel()` Service — Terminal State Check

The existing `cancel()` uses `$status->isTerminal()` which covers `completed` and `cancelled`. This is correct per the backlog. No changes needed.

---

## `reschedule()` Service — Status Validation

The HLD states only `confirmed` appointments can be rescheduled (not `pending`, not terminal). Add guard:

```php
if ($appointment->status->isTerminal()) {
    throw new \InvalidArgumentException("Cannot reschedule a terminal appointment.");
}
```

---

## Response Shape Consistency

All endpoints return `AppointmentResource` which wraps in `data`. The `confirm`, `cancel`, `reschedule` endpoints follow the same pattern.

---

## `dealership_uuid` Missing from `StoreAppointmentRequest`

The backlog requires `dealership_uuid` in the booking payload. Currently `dealership_id` is derived from the bay's dealership. This is correct — no client-supplied `dealership_uuid` needed since the bay already scopes it. No change required.
