# Appointment Workflow Changes - Pending to Confirmed Flow

## Overview

This document outlines the changes required to implement a two-step appointment booking process where appointments start as `pending` and require confirmation by service advisors or technicians before becoming `confirmed`.

## Current vs. Proposed Workflow

### Current (Implemented)

```
Customer books → Appointment immediately `confirmed`
```

### Proposed (New Requirement)

```
Customer books → Appointment `pending` → Service Advisor/Technician confirms → Appointment `confirmed`
```

## Business Rationale

- Gives dealerships control over accepting appointments
- Allows technicians to review their schedule before committing
- Prevents automatic booking when resources might not actually be available
- Aligns with real-world dealership operations

## Required Changes

### 1. User Roles Update

**Current Roles:**

- `customer` - Can book and manage own appointments
- `service_advisor` - Can manage all appointments

**New Roles:**

- `customer` - Can book (creates `pending`) and manage own appointments
- `service_advisor` - Can manage all appointments, confirm any appointment
- `technician` - Can view assigned appointments, confirm own assigned appointments

### 2. Database Schema Changes

#### Add `user_id` to `technicians` table

```sql
ALTER TABLE technicians ADD COLUMN user_id BIGINT UNSIGNED NULL;
ALTER TABLE technicians ADD CONSTRAINT fk_technicians_user
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL;
ALTER TABLE technicians ADD UNIQUE INDEX idx_technicians_user_id (user_id);
```

**Purpose**: Link technician records to user accounts for authentication

#### Update `users` table migration

Add `technician` to role enum:

```php
$table->enum('role', ['customer', 'service_advisor', 'technician'])->default('customer');
```

### 3. Appointment Status Flow Changes

**Current Status Flow:**

```
confirmed → in_progress → completed
confirmed → cancelled
```

**New Status Flow:**

```
pending → confirmed → in_progress → completed
pending → cancelled (customer or advisor can cancel pending)
confirmed → cancelled (customer or advisor can cancel confirmed)
```

**Status Transition Rules:**

- `pending` → `confirmed`: Only service_advisor or assigned technician
- `pending` → `cancelled`: Customer, service_advisor, or assigned technician
- `confirmed` → `in_progress`: Only assigned technician or service_advisor
- `confirmed` → `cancelled`: Customer or service_advisor
- `in_progress` → `completed`: Only assigned technician or service_advisor
- `completed` → (terminal, no transitions)
- `cancelled` → (terminal, no transitions)

### 4. New API Endpoints

#### POST /api/v1/technicians (Epic 3.5 - New)

Register a technician with user account

- Creates User with role `technician`
- Creates Technician profile linked to User
- Requires: first_name, last_name, email, password, dealership_uuid, specializations[]

#### POST /api/v1/login

Update to support all three roles (customer, service_advisor, technician)

#### PATCH /api/v1/appointments/{uuid}/confirm (Epic 6.4 - New)

Confirm a pending appointment

- Authorization: service_advisor (any appointment) OR technician (own assigned appointments only)
- Validates appointment is in `pending` status
- Transitions to `confirmed`
- Returns updated AppointmentResource

#### GET /api/v1/appointments/pending (Epic 6.5 - New)

List pending appointments

- service_advisor: sees all pending appointments
- technician: sees only pending appointments assigned to them
- customer: not allowed (403)

### 5. Authorization Changes

#### Technician Permissions

- **Can view**: Own assigned appointments (any status)
- **Can confirm**: Own assigned `pending` appointments
- **Can update status**: Own assigned appointments (`in_progress`, `completed`)
- **Cannot**: Book appointments, cancel appointments, reschedule appointments, view other technicians' appointments

#### Service Advisor Permissions (unchanged)

- **Can view**: All appointments
- **Can confirm**: Any `pending` appointment
- **Can manage**: All appointment operations

#### Customer Permissions (updated)

- **Can book**: Creates `pending` appointment (not `confirmed`)
- **Can view**: Own appointments only
- **Can cancel**: Own `pending` or `confirmed` appointments
- **Can reschedule**: Own `confirmed` appointments only (not `pending`)

### 6. Booking Logic Changes

#### Current: POST /api/v1/appointments

```php
// Creates appointment with status='confirmed'
$appointment = Appointment::create([
    'status' => AppointmentStatus::CONFIRMED,
    // ...
]);
```

#### New: POST /api/v1/appointments

```php
// Creates appointment with status='pending'
$appointment = Appointment::create([
    'status' => AppointmentStatus::PENDING,
    // ...
]);

// Note: Still validates availability, but doesn't "lock" the slot
// until confirmed by service advisor/technician
```

### 7. Availability Logic Changes

**Current:**

- Only `confirmed`, `in_progress` appointments block slots

**New:**

- Both `pending` AND `confirmed` AND `in_progress` appointments block slots
- Rationale: Prevent double-booking even for pending appointments

**Overlap Query Update:**

```php
// Before
->whereIn('status', [
    AppointmentStatus::CONFIRMED,
    AppointmentStatus::IN_PROGRESS,
])

// After
->whereIn('status', [
    AppointmentStatus::PENDING,
    AppointmentStatus::CONFIRMED,
    AppointmentStatus::IN_PROGRESS,
])
```

### 8. Testing Changes

#### New Test Cases Required

**Technician Registration:**

- Register technician with specializations
- Technician can login
- Technician linked to User account

**Appointment Confirmation:**

- Service advisor can confirm any pending appointment
- Technician can confirm own assigned pending appointment
- Technician cannot confirm other technician's appointment
- Customer cannot confirm appointment (403)
- Cannot confirm already-confirmed appointment (422)
- Cannot confirm cancelled appointment (422)

**Booking Creates Pending:**

- Customer books appointment → status is `pending`
- Pending appointment appears in availability as "blocked"
- Pending appointment can be confirmed

**Authorization:**

- Technician can only view own assigned appointments
- Technician cannot view other appointments (403)
- Service advisor can view all appointments

### 9. Documentation Updates Required

#### Files to Update:

1. `docs/backlog_keyloop_scheduler.md`
    - Update Key Assumptions table
    - Update Story 3.1 (add password to customer registration) ✓
    - Add Story 3.5 (Technician Registration)
    - Update Story 6.1 (booking creates `pending`)
    - Add Story 6.4 (Confirm Appointment)
    - Add Story 6.5 (List Pending Appointments)

2. `docs/highleveldesign_keyloop_scheduler.md`
    - Update Section 1 (Assumptions)
    - Update Section 3 (User Roles)
    - Update Section 5 (Appointment Status Flow)
    - Update Section 7 (Authorization Matrix)

3. `docs/openapi.yaml`
    - Add POST /technicians
    - Add PATCH /appointments/{uuid}/confirm
    - Add GET /appointments/pending
    - Update POST /appointments (creates `pending`)
    - Update AppointmentStatus enum examples

4. `.kiro/specs/customer-domain-api/design.md`
    - Update to reflect password requirement ✓

5. `.kiro/specs/core-booking/design.md`
    - Update booking logic (creates `pending`)
    - Add confirmation logic

6. `docs/AUTHENTICATION.md`
    - Add technician registration flow ✓
    - Update roles section

7. `product.md` (steering file)
    - Update "Two user roles" to "Three user roles"
    - Add technician role description

## Implementation Order

### Phase 1: Database & Models (Epic 2 Extension)

1. Add migration for `user_id` to `technicians` table
2. Update `users` migration to include `technician` role
3. Update Technician model with User relationship
4. Update User model with Technician relationship

### Phase 2: Technician Registration (Epic 3.5 - New)

1. Create TechnicianService
2. Create TechnicianController
3. Create StoreT technicianRequest
4. Create TechnicianResource
5. Add routes for technician registration
6. Update seeders to create technician users
7. Write tests

### Phase 3: Appointment Confirmation (Epic 6.4 - New)

1. Add `confirm()` method to AppointmentService
2. Add `confirm()` method to AppointmentController
3. Create ConfirmAppointmentRequest (authorization logic)
4. Update AppointmentResource (no changes needed)
5. Add route: PATCH /appointments/{uuid}/confirm
6. Write tests

### Phase 4: Update Booking Logic (Epic 6.1 - Modify)

1. Update AppointmentService::book() to create `pending` status
2. Update tests to expect `pending` status
3. Update availability logic to include `pending` in overlap check

### Phase 5: Pending Appointments List (Epic 6.5 - New)

1. Add `listPending()` method to AppointmentService
2. Add `pending()` method to AppointmentController
3. Add authorization logic (service_advisor or technician)
4. Add route: GET /appointments/pending
5. Write tests

### Phase 6: Authorization Updates

1. Update RoleMiddleware to support `technician` role
2. Update appointment authorization logic
3. Add technician-specific authorization checks
4. Update tests

### Phase 7: Documentation

1. Update all documentation files listed above
2. Update OpenAPI spec
3. Create migration guide for existing data

## Migration Strategy for Existing Data

If there are existing appointments in the database:

```sql
-- Option 1: Mark all existing appointments as confirmed (recommended)
UPDATE appointments
SET status = 'confirmed'
WHERE status = 'pending' AND created_at < '2026-03-22';

-- Option 2: Keep existing pending appointments as-is
-- (They will need to be confirmed manually)
```

## Breaking Changes

⚠️ **API Breaking Changes:**

1. **POST /api/v1/appointments** now creates `pending` appointments instead of `confirmed`
    - Clients expecting immediate confirmation will need to handle `pending` status
    - Clients may need to poll or implement webhooks for confirmation notifications

2. **Availability queries** now include `pending` appointments
    - Slots may appear less available than before

3. **New role** `technician` added
    - Existing authorization logic may need updates

## Backward Compatibility

To maintain backward compatibility during transition:

1. Add feature flag: `REQUIRE_APPOINTMENT_CONFIRMATION=true`
2. When `false`, appointments are created as `confirmed` (old behavior)
3. When `true`, appointments are created as `pending` (new behavior)
4. Default to `true` for new installations

## Testing Checklist

- [ ] Technician can register with user account
- [ ] Technician can login
- [ ] Customer books appointment → status is `pending`
- [ ] Service advisor can confirm any pending appointment
- [ ] Technician can confirm own assigned pending appointment
- [ ] Technician cannot confirm other's appointment
- [ ] Customer cannot confirm appointment
- [ ] Pending appointments block availability slots
- [ ] Confirmed appointments still work as before
- [ ] Authorization matrix enforced for all roles
- [ ] All existing tests updated and passing

## Timeline Estimate

- Phase 1 (Database): 0.5 days
- Phase 2 (Technician Registration): 1.5 days
- Phase 3 (Confirmation): 1 day
- Phase 4 (Booking Update): 0.5 days
- Phase 5 (Pending List): 0.5 days
- Phase 6 (Authorization): 1 day
- Phase 7 (Documentation): 1 day

**Total: ~6 days**

## Questions to Resolve

1. Should pending appointments expire after X hours/days?
2. Should customers be notified when their appointment is confirmed?
3. Can technicians reject appointments, or only service advisors?
4. Should there be a limit on pending appointments per customer?
5. What happens if a technician is deleted/deactivated with pending appointments?
