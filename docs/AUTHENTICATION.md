# Authentication Guide

## Overview

The Keyloop Service Scheduler API uses Laravel Sanctum for token-based authentication. All protected endpoints require a Bearer token in the `Authorization` header.

## Customer Registration & Login Flow

### 1. Register a New Customer

**POST** `/api/v1/customers`

Request:

```json
{
    "first_name": "John",
    "last_name": "Doe",
    "email": "john.doe@example.com",
    "phone": "+1-555-0123",
    "password": "securepassword123",
    "password_confirmation": "securepassword123"
}
```

Response (201):

```json
{
    "data": {
        "uuid": "a3f2c8e1-4b5d-4c9a-8f7e-1a2b3c4d5e6f",
        "first_name": "John",
        "last_name": "Doe",
        "email": "john.doe@example.com",
        "phone": "+1-555-0123",
        "created_at": "2025-06-15T10:30:00Z",
        "updated_at": "2025-06-15T10:30:00Z"
    }
}
```

**Important Notes:**

- Registration creates both a Customer profile and a User account
- Password must be at least 8 characters
- Password confirmation is required (`password_confirmation` field must match `password`)
- Email must be unique across both customers and users
- After registration, use the same email/password to login

### 2. Login with Credentials

**POST** `/api/v1/login`

Request:

```json
{
    "email": "john.doe@example.com",
    "password": "securepassword123"
}
```

Response (200):

```json
{
    "data": {
        "token": "1|abc123...",
        "user": {
            "uuid": "a3f2c8e1-4b5d-4c9a-8f7e-1a2b3c4d5e6f",
            "name": "John Doe",
            "email": "john.doe@example.com",
            "role": "customer"
        }
    }
}
```

## Test Users

After running `make migrate-fresh`, two test users are created:

### Customer User

- **Email**: `customer@example.com`
- **Password**: `password`
- **Role**: `customer`
- **Permissions**: Can only access own appointments and profile

### Service Advisor User

- **Email**: `advisor@example.com`
- **Password**: `password`
- **Role**: `service_advisor`
- **Permissions**: Can access all appointments and customer profiles

## Authentication Endpoints

### Get Current User

**GET** `/api/v1/me`

Headers:

```
Authorization: Bearer 1|abc123...
```

Response (200):

```json
{
    "data": {
        "uuid": "a3f2c8e1-4b5d-4c9a-8f7e-1a2b3c4d5e6f",
        "name": "John Doe",
        "email": "john.doe@example.com",
        "role": "customer"
    }
}
```

### Logout

**POST** `/api/v1/logout`

Headers:

```
Authorization: Bearer 1|abc123...
```

Response (200):

```json
{
    "message": "Logged out successfully"
}
```

## Complete Registration & Login Example

### Using cURL

```bash
# 1. Register a new customer
curl -X POST http://localhost:8000/api/v1/customers \
  -H "Content-Type: application/json" \
  -d '{
    "first_name": "Jane",
    "last_name": "Smith",
    "email": "jane.smith@example.com",
    "phone": "+1-555-0199",
    "password": "mypassword123",
    "password_confirmation": "mypassword123"
  }'

# 2. Login with the registered credentials
TOKEN=$(curl -s -X POST http://localhost:8000/api/v1/login \
  -H "Content-Type: application/json" \
  -d '{"email":"jane.smith@example.com","password":"mypassword123"}' \
  | jq -r '.data.token')

# 3. Use token for authenticated requests
curl -X GET http://localhost:8000/api/v1/me \
  -H "Authorization: Bearer $TOKEN"

# 4. Access customer profile
CUSTOMER_UUID=$(curl -s -X GET http://localhost:8000/api/v1/me \
  -H "Authorization: Bearer $TOKEN" \
  | jq -r '.data.uuid')

curl -X GET "http://localhost:8000/api/v1/customers/$CUSTOMER_UUID" \
  -H "Authorization: Bearer $TOKEN"
```

### Using Postman/Insomnia

1. **Register Customer**
    - Method: POST
    - URL: `http://localhost:8000/api/v1/customers`
    - Body (JSON):
        ```json
        {
            "first_name": "Jane",
            "last_name": "Smith",
            "email": "jane.smith@example.com",
            "phone": "+1-555-0199",
            "password": "mypassword123",
            "password_confirmation": "mypassword123"
        }
        ```

2. **Login**
    - Method: POST
    - URL: `http://localhost:8000/api/v1/login`
    - Body (JSON):
        ```json
        {
            "email": "jane.smith@example.com",
            "password": "mypassword123"
        }
        ```
    - Copy the `token` from the response

3. **Use Token for Authenticated Requests**
    - Add header: `Authorization: Bearer {token}`
    - Replace `{token}` with your actual token

## Error Responses

### Registration Errors

#### Missing Password (422)

```json
{
    "type": "https://api.unified-scheduler.com/errors/validation",
    "title": "Validation Error",
    "status": 422,
    "detail": "The given data was invalid.",
    "errors": {
        "password": ["The password field is required."]
    }
}
```

#### Password Confirmation Mismatch (422)

```json
{
    "type": "https://api.unified-scheduler.com/errors/validation",
    "title": "Validation Error",
    "status": 422,
    "detail": "The given data was invalid.",
    "errors": {
        "password": ["The password field confirmation does not match."]
    }
}
```

#### Password Too Short (422)

```json
{
    "type": "https://api.unified-scheduler.com/errors/validation",
    "title": "Validation Error",
    "status": 422,
    "detail": "The given data was invalid.",
    "errors": {
        "password": ["The password field must be at least 8 characters."]
    }
}
```

#### Duplicate Email (422)

```json
{
    "type": "https://api.unified-scheduler.com/errors/validation",
    "title": "Validation Error",
    "status": 422,
    "detail": "The given data was invalid.",
    "errors": {
        "email": ["The email has already been taken."]
    }
}
```

### Login Errors

#### Invalid Credentials (422)

```json
{
    "type": "https://api.unified-scheduler.com/errors/validation",
    "title": "Validation Error",
    "status": 422,
    "detail": "The given data was invalid.",
    "errors": {
        "email": ["The provided credentials are incorrect."]
    }
}
```

### Authentication Errors

#### Missing Authentication (401)

```json
{
    "type": "https://api.unified-scheduler.com/errors/unauthorized",
    "title": "Unauthorized",
    "status": 401,
    "detail": "Authentication is required to access this resource."
}
```

#### Insufficient Permissions (403)

```json
{
    "type": "https://api.unified-scheduler.com/errors/forbidden",
    "title": "Forbidden",
    "status": 403,
    "detail": "You do not have permission to access this resource."
}
```

## Rate Limiting

- **Registration endpoint**: 60 requests per minute per IP
- **Login endpoint**: 60 requests per minute per IP
- **Authenticated endpoints**: 300 requests per minute per user
- **Appointment booking**: 10 requests per minute per user

When rate limit is exceeded, you'll receive a `429 Too Many Requests` response.

## Security Notes

- Passwords are hashed using bcrypt before storage
- Tokens do not expire by default (configure in `config/sanctum.php` if needed)
- Logout revokes the current token only (user may have multiple active tokens)
- Always use HTTPS in production
- Store tokens securely (never in localStorage for web apps - use httpOnly cookies)
- Password must be at least 8 characters (no maximum length enforced)
