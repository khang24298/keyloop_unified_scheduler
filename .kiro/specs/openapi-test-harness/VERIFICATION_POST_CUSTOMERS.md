# Verification: POST /customers via Swagger UI

## Status: ✅ READY FOR MANUAL VERIFICATION

## Prerequisites Verified

- ✅ Docker containers are running
- ✅ Database migrations are applied
- ✅ Database is seeded
- ✅ Swagger UI is accessible at http://localhost:8080
- ✅ Endpoint tested programmatically and returns 201

## Manual Verification Steps

### 1. Access Swagger UI

Open your browser and navigate to:

```
http://localhost:8080
```

You should see the Swagger UI interface with the title "Keyloop Unified Service Scheduler API".

### 2. Locate the POST /customers Endpoint

- Scroll down or use the search to find the **Customers** section
- Click on the **POST /customers** endpoint to expand it
- The endpoint should show:
    - **Summary**: "Register a new customer"
    - **Description**: Details about creating a customer account with login credentials
    - **No authentication required** (no lock icon)

### 3. Execute the Request

Click the **"Try it out"** button in the top right of the endpoint section.

### 4. Enter Request Body

Replace the example request body with the following valid data:

```json
{
    "first_name": "John",
    "last_name": "Doe",
    "email": "john.doe.swagger.test@example.com",
    "phone": "+1-555-0123",
    "password": "securepassword123",
    "password_confirmation": "securepassword123"
}
```

**Important**: Use a unique email address each time you test. You can append a timestamp or random number to ensure uniqueness.

### 5. Click "Execute"

Click the blue **"Execute"** button at the bottom of the request section.

### 6. Verify the Response

#### Expected Response Code: **201 Created**

The response should show:

- **Status Code**: `201`
- **Response Body** containing a `CustomerResource` with:
    - `uuid` (string, UUID format)
    - `first_name` (string, "John")
    - `last_name` (string, "Doe")
    - `email` (string, the email you provided)
    - `phone` (string, "+1-555-0123")
    - `created_at` (string, ISO 8601 timestamp in UTC)
    - `updated_at` (string, ISO 8601 timestamp in UTC)

#### Example Expected Response:

```json
{
    "data": {
        "uuid": "550e8400-e29b-41d4-a716-446655440000",
        "first_name": "John",
        "last_name": "Doe",
        "email": "john.doe.swagger.test@example.com",
        "phone": "+1-555-0123",
        "created_at": "2026-03-22T08:45:19+00:00",
        "updated_at": "2026-03-22T08:45:19+00:00"
    }
}
```

### 7. Verify Response Headers

Check the response headers section:

- `Content-Type` should be `application/json`
- Response should include standard Laravel headers

## Success Criteria

✅ **All of the following must be true:**

1. Swagger UI successfully displays the POST /customers endpoint
2. The "Try it out" button is clickable and enables the request body editor
3. Clicking "Execute" sends the request without errors
4. Response status code is **201 Created**
5. Response body contains a valid `CustomerResource` JSON object
6. All required fields are present in the response (uuid, first_name, last_name, email, phone, created_at, updated_at)
7. The `uuid` field is a valid UUID format
8. The timestamps are in ISO 8601 format with UTC timezone

## Troubleshooting

### Issue: 422 Validation Error - "The email has already been taken"

**Solution**: Use a different email address. The email must be unique in the system.

### Issue: 422 Validation Error - "The password field confirmation does not match"

**Solution**: Ensure `password` and `password_confirmation` fields have identical values.

### Issue: 422 Validation Error - "The password field must be at least 8 characters"

**Solution**: Use a password with at least 8 characters.

### Issue: Swagger UI shows "Failed to fetch"

**Solution**:

1. Verify the API is running: `curl http://localhost:8000/api/v1/health`
2. Check Docker containers: `docker compose ps`
3. Restart containers if needed: `make restart`

### Issue: Swagger UI doesn't load

**Solution**:

1. Verify Swagger container is running: `docker compose ps | grep swagger`
2. Restart Swagger: `docker compose restart swagger`
3. Check logs: `docker compose logs swagger`

## Automated Verification (Alternative)

If you prefer to verify programmatically instead of using Swagger UI:

```bash
curl -X POST http://localhost:8000/api/v1/customers \
  -H "Content-Type: application/json" \
  -H "Accept: application/json" \
  -d '{
    "first_name": "Test",
    "last_name": "User",
    "email": "test.user.'$(date +%s)'@example.com",
    "phone": "+1-555-0199",
    "password": "password123",
    "password_confirmation": "password123"
  }' \
  -w "\nHTTP_STATUS:%{http_code}\n"
```

Expected output should include `HTTP_STATUS:201` and a JSON response with the customer data.

## Notes

- This is a **public endpoint** - no authentication required for customer registration
- The endpoint creates both a `Customer` record and a `User` record for authentication
- After registration, the customer can login using the same email/password via `POST /login`
- The `password` field is hashed and never returned in responses
- Email addresses are unique across the system and cannot be reused

## Completion

Once you have successfully verified all success criteria above, this task is complete. Mark the task as done in the tasks.md file.
