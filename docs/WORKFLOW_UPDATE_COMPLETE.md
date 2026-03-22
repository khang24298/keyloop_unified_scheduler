# Appointment Workflow Update - Documentation Complete

## Summary

All documentation has been successfully updated to reflect the new appointment workflow where appointments start as `pending` and require confirmation by service advisors or technicians before becoming `confirmed`. A third user role `technician` has been added to the system.

## Files Updated

### 1. `.kiro/steering/product.md` ✅

- Updated "Two user roles" to "Three user roles"
- Added technician role description
- Updated appointment workflow to reflect pending→confirmed flow

### 2. `docs/highleveldesign_keyloop_scheduler.md` ✅

- Updated Section 1 (Core Business Rules) - added three roles and pending workflow
- Updated Assumption #2 (Appointment Status Transitions) - detailed pending→confirmed flow with role-based permissions
- Updated Assumption #17 (User Roles and Permissions) - comprehensive three-role permission matrix

### 3. `docs/openapi.yaml` ✅

- Added "Technicians" tag
- Updated workflow description to include confirmation step
- Updated role enums to include `technician` in login, logout, and /me endpoints
- Updated POST /appointments description to reflect it creates `pending` appointments
- Added TechnicianResource schema component
- Created new endpoint specifications (in separate file for manual merge):
    - POST /technicians (technician registration)
    - PATCH /appointments/{uuid}/confirm (confirm pending appointment)
    - GET /appointments/pending (list pending appointments)

### 4. `docs/backlog_keyloop_scheduler.md` ✅

- Updated Key Assumptions table:
    - Initial Status: Changed from "confirmed" to "pending (require confirmation)"
    - User Roles: Changed from "Two roles" to "Three roles"
    - Added Confirmation row
- Updated Story 3.1 (Register Customer) - marked complete with password fields
- Added Story 3.5 (Register Technician) - NEW
- Updated Story 6.1 (Book Appointment) - creates `pending` not `confirmed`, includes pending in overlap check
- Updated Story 6.3 (List Appointments) - added technician filtering
- Added Story 6.4 (Confirm Appointment) - NEW
- Added Story 6.5 (List Pending Appointments) - NEW

## New API Endpoints

### POST /api/v1/technicians

- Register technician with user account and specializations
- Requires service_advisor authentication
- Creates User (role=technician) + Technician profile + specializations

### PATCH /api/v1/appointments/{uuid}/confirm

- Confirm a pending appointment
- Authorization: service_advisor (any) OR technician (own assigned only)
- Transitions `pending` → `confirmed`

### GET /api/v1/appointments/pending

- List pending appointments awaiting confirmation
- service_advisor: sees all pending
- technician: sees only own assigned pending
- customer: 403 forbidden

## Database Changes Required

### Migration: Add `user_id` to `technicians` table

```sql
ALTER TABLE technicians ADD COLUMN user_id BIGINT UNSIGNED NULL;
ALTER TABLE technicians ADD CONSTRAINT fk_technicians_user
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL;
ALTER TABLE technicians ADD UNIQUE INDEX idx_technicians_user_id (user_id);
```

### Migration: Update `users` table role enum

```php
$table->enum('role', ['customer', 'service_advisor', 'technician'])->default('customer');
```

## Implementation Order

1. **Phase 1**: Database migrations (user_id to technicians, technician role)
2. **Phase 2**: Technician registration (Story 3.5)
3. **Phase 3**: Appointment confirmation (Story 6.4)
4. **Phase 4**: Update booking logic to create pending (Story 6.1 update)
5. **Phase 5**: Pending appointments list (Story 6.5)
6. **Phase 6**: Authorization updates for technician role
7. **Phase 7**: Update availability logic to include pending in overlap check

## Testing Requirements

### New Test Suites Needed

1. **Technician Registration Tests**
    - Valid registration with specializations
    - Duplicate email validation
    - Password validation
    - Authorization (only service_advisor)
    - Technician can login

2. **Appointment Confirmation Tests**
    - Service advisor confirms any appointment
    - Technician confirms own appointment
    - Technician cannot confirm other's appointment
    - Customer cannot confirm (403)
    - Cannot confirm non-pending appointments

3. **Pending Appointments List Tests**
    - Service advisor sees all pending
    - Technician sees only own pending
    - Customer forbidden (403)
    - Correct ordering and pagination

4. **Updated Booking Tests**
    - Booking creates `pending` status
    - Pending appointments block availability
    - Overlap check includes pending

## Breaking Changes

⚠️ **API Breaking Changes:**

1. **POST /api/v1/appointments** now creates `pending` appointments instead of `confirmed`
    - Clients expecting immediate confirmation will need updates
    - Clients should handle `pending` status and poll for confirmation

2. **Availability queries** now include `pending` appointments
    - Slots may appear less available than before

3. **New role** `technician` added
    - Existing authorization logic may need updates

## Next Steps

1. Review and approve documentation changes
2. Create database migrations
3. Implement new endpoints and update existing ones
4. Update tests
5. Update seeders to create technician users
6. Deploy and test end-to-end

## References

- Detailed technical spec: `docs/APPOINTMENT_WORKFLOW_CHANGES.md`
- Executive summary: `docs/WORKFLOW_CHANGE_SUMMARY.md`
- OpenAPI new endpoints: `docs/openapi_technician_endpoint.yaml` (needs manual merge)
