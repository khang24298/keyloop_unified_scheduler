# Appointment List Endpoint Update

## Summary

Removed the dedicated `/api/v1/appointments/pending` endpoint and enhanced the existing `/api/v1/appointments` list endpoint with comprehensive filtering capabilities.

## Changes Made

### API Endpoints

**Removed:**

- `GET /api/v1/appointments/pending` - Dedicated pending appointments endpoint

**Enhanced:**

- `GET /api/v1/appointments` - Now supports filtering by all appointment attributes

### New Query Parameters

The list appointments endpoint now accepts the following filters:

- `customer_uuid` - Filter by customer (service advisors only)
- `dealership_uuid` - Filter by dealership (NEW)
- `technician_uuid` - Filter by technician (NEW)
- `status` - Filter by appointment status (pending, confirmed, in_progress, completed, cancelled)
- `from` - Filter appointments from date (inclusive)
- `to` - Filter appointments to date (inclusive)
- `per_page` - Results per page (1-100, default 20)
- `cursor` - Pagination cursor

### Usage Examples

**Get pending appointments (replaces old `/appointments/pending`):**

```
GET /api/v1/appointments?status=pending
```

**Get pending appointments for a specific technician:**

```
GET /api/v1/appointments?status=pending&technician_uuid={uuid}
```

**Get all appointments for a dealership:**

```
GET /api/v1/appointments?dealership_uuid={uuid}
```

**Get confirmed appointments in a date range:**

```
GET /api/v1/appointments?status=confirmed&from=2026-04-01&to=2026-04-30
```

### Code Changes

**Modified Files:**

- `app/Http/Controllers/Api/V1/AppointmentController.php` - Removed `pending()` method, updated `index()` to use renamed service method
- `app/Http/Requests/Appointment/ListAppointmentsRequest.php` - Added `dealership_uuid` and `technician_uuid` validation rules
- `app/Services/Domain/Scheduling/AppointmentService.php` - Renamed `listForCustomer()` to `list()`, removed `listPending()`, added dealership and technician filtering
- `routes/api.php` - Removed `/appointments/pending` route
- `docs/openapi.yaml` - Removed pending endpoint definition, enhanced list endpoint documentation
- `tests/Feature/Appointment/PendingAppointmentsTest.php` - Updated all tests to use `?status=pending` filter
- `tests/Feature/Appointment/AppointmentApiTest.php` - Added tests for new filters

### Benefits

1. **Simplified API** - One endpoint for all listing needs instead of multiple specialized endpoints
2. **More Flexible** - Clients can combine filters (e.g., pending appointments for a specific dealership and technician)
3. **Consistent** - All filtering follows the same pattern
4. **RESTful** - Better adherence to REST principles with resource-based filtering

### Migration Guide

For API consumers currently using `/api/v1/appointments/pending`:

**Before:**

```
GET /api/v1/appointments/pending?dealership_uuid={uuid}
```

**After:**

```
GET /api/v1/appointments?status=pending&dealership_uuid={uuid}
```

### Testing

All 106 appointment-related tests pass, including:

- 8 tests specifically for pending appointment filtering
- 2 new tests for dealership and technician UUID filtering
- All existing appointment lifecycle tests
