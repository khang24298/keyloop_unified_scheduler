# Verification: POST /appointments with Missing Field → 422

**Task**: Execute `POST /appointments` from Swagger UI with missing field → 422  
**Date**: 2026-03-22  
**Status**: ✅ PASSED

## Test Setup

1. **Registered test customer**:
    - Email: `test.verification.1774169796@example.com`
    - Password: `password123`

2. **Obtained authentication token**:
    - Token: `8|K9ZiVoJWHL4V0tdYMVNdib2BUUuetW3fzvFmJiQe82698671`
    - Customer UUID: `a243f3a8-ae47-4737-8d92-003718bf1467`

## Test Execution

### Request

```bash
POST http://localhost:8000/api/v1/appointments
Authorization: Bearer 8|K9ZiVoJWHL4V0tdYMVNdib2BUUuetW3fzvFmJiQe82698671
Content-Type: application/json
```

### Request Body (Missing `vehicle_uuid` field)

```json
{
    "customer_uuid": "a243f3a8-ae47-4737-8d92-003718bf1467",
    "service_type_uuid": "660e8400-e29b-41d4-a716-446655440000",
    "technician_uuid": "770e8400-e29b-41d4-a716-446655440000",
    "service_bay_uuid": "880e8400-e29b-41d4-a716-446655440000",
    "scheduled_start_at": "2026-04-01T09:00:00Z"
}
```

### Response

**HTTP Status Code**: `422 Unprocessable Entity`

```json
{
    "type": "https://api.unified-scheduler.com/errors/validation",
    "title": "Validation Error",
    "status": 422,
    "detail": "The given data was invalid.",
    "errors": {
        "vehicle_uuid": ["The vehicle uuid field is required."],
        "service_type_uuid": ["The selected service type uuid is invalid."],
        "technician_uuid": ["The selected technician uuid is invalid."],
        "service_bay_uuid": ["The selected service bay uuid is invalid."]
    }
}
```

## Verification Results

✅ **HTTP 422 Response**: Confirmed  
✅ **RFC 7807 Problem Details Format**: Confirmed

- `type`: `https://api.unified-scheduler.com/errors/validation`
- `title`: `Validation Error`
- `status`: `422`
- `detail`: `The given data was invalid.`
- `errors`: Field-level validation errors

✅ **Missing Field Error Message**: Confirmed

- Primary error: `"vehicle_uuid": ["The vehicle uuid field is required."]`
- Additional validation errors for invalid UUIDs (non-existent resources)

## Required Fields for POST /appointments

Based on `app/Http/Requests/Appointment/StoreAppointmentRequest.php`:

1. `customer_uuid` (required, must exist in customers table)
2. `vehicle_uuid` (required, must exist in vehicles table) ← **Omitted in test**
3. `service_type_uuid` (required, must exist in service_types table)
4. `technician_uuid` (required, must exist in technicians table)
5. `service_bay_uuid` (required, must exist in service_bays table)
6. `scheduled_start_at` (required, must be a valid date after or equal to now)
7. `notes` (optional, max 1000 characters)

## Conclusion

The `POST /appointments` endpoint correctly validates required fields and returns a **422 Unprocessable Entity** response with proper RFC 7807 Problem Details format when a required field is missing. The error message clearly indicates which field is missing (`vehicle_uuid`) and provides additional validation feedback for other invalid fields.

**Task Status**: ✅ COMPLETE
