# OpenAPI Specification Updates

## Summary

Updated the OpenAPI specification (`docs/openapi.yaml`) to include authentication endpoints and updated customer registration with password fields.

## Changes Made

### 1. New Tag: Authentication

Added a new tag for authentication-related endpoints:

```yaml
- name: Authentication
  description: User authentication and session management
```

### 2. New Endpoints

#### POST /login

- **Summary**: Login and obtain Bearer token
- **Request Body**:
    - `email` (required, string, email format)
    - `password` (required, string, password format)
- **Response 200**: Returns Bearer token and user information
    ```json
    {
        "data": {
            "token": "1|abc123...",
            "user": {
                "uuid": "...",
                "name": "John Doe",
                "email": "john.doe@example.com",
                "role": "customer"
            }
        }
    }
    ```
- **Response 422**: Invalid credentials

#### POST /logout

- **Summary**: Logout and revoke current token
- **Security**: Requires Bearer token
- **Response 200**: Success message
- **Response 401**: Unauthenticated

#### GET /me

- **Summary**: Get current authenticated user
- **Security**: Requires Bearer token
- **Response 200**: Current user information
- **Response 401**: Unauthenticated

### 3. Updated Customer Registration (POST /customers)

#### Added Required Fields

- `password` (string, min 8 characters, password format)
- `password_confirmation` (string, min 8 characters, must match password)

#### Updated Description

Changed from:

> Create a new customer account. Email must be unique.

To:

> Create a new customer account with login credentials.
> This creates both a Customer profile and a User account for authentication.
> Email must be unique. After registration, use the same email/password to login.

#### Enhanced Examples

Added multiple validation error examples:

- Duplicate email
- Password confirmation mismatch
- Password too short

#### Complete Request Example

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

### 4. New Schema Components

#### UnauthorizedError

```yaml
UnauthorizedError:
    type: object
    required: [type, title, status, detail]
    properties:
        type:
            type: string
            example: "https://api.keyloop.com/errors/unauthorized"
        title:
            type: string
            example: "Unauthorized"
        status:
            type: integer
            example: 401
        detail:
            type: string
            example: "Authentication is required to access this resource."
```

#### ForbiddenError

```yaml
ForbiddenError:
    type: object
    required: [type, title, status, detail]
    properties:
        type:
            type: string
            example: "https://api.keyloop.com/errors/forbidden"
        title:
            type: string
            example: "Forbidden"
        status:
            type: integer
            example: 403
        detail:
            type: string
            example: "You do not have permission to access this resource."
```

### 5. Updated Workflow Description

Updated the API workflow in the info section:

```yaml
## Workflow
1. Register customer (POST /customers) with email and password
2. Login (POST /login) to obtain Bearer token
3. Register vehicle (POST /customers/{uuid}/vehicles)
4. Check availability (GET /availability/slots, /availability/technicians, /availability/service-bays)
5. Book appointment (POST /appointments) — re-validates atomically
6. Manage appointment (GET, PATCH /appointments/{uuid})
```

## Testing the Spec

### Using Swagger UI

1. Start the application:

    ```bash
    make up
    ```

2. Access Swagger UI:

    ```
    http://localhost:8080
    ```

3. Test the authentication flow:
    - Try POST /customers to register
    - Try POST /login with the credentials
    - Copy the token from the response
    - Click "Authorize" button in Swagger UI
    - Enter: `Bearer {your-token}`
    - Test protected endpoints

### Using OpenAPI Validator

```bash
# Install validator
npm install -g @apidevtools/swagger-cli

# Validate the spec
swagger-cli validate docs/openapi.yaml
```

## Breaking Changes

⚠️ **Breaking Change**: Customer registration (POST /customers) now requires two additional fields:

- `password` (required)
- `password_confirmation` (required)

Clients must update their registration requests to include these fields.

## Backward Compatibility

All other endpoints remain unchanged:

- Customer profile retrieval (GET /customers/{uuid})
- Customer profile updates (PATCH /customers/{uuid})
- Vehicle endpoints
- Availability endpoints
- Appointment endpoints

## Security Scheme

The existing `BearerAuth` security scheme is now used by the new authentication endpoints:

```yaml
securitySchemes:
    BearerAuth:
        type: http
        scheme: bearer
        bearerFormat: JWT
        description: |
            Laravel Sanctum bearer token. Obtain by registering a customer and logging in.
            Include in Authorization header: `Authorization: Bearer {token}`
```

## Complete Authentication Flow Example

```bash
# 1. Register customer
curl -X POST http://localhost:8000/api/v1/customers \
  -H "Content-Type: application/json" \
  -d '{
    "first_name": "Jane",
    "last_name": "Smith",
    "email": "jane@example.com",
    "phone": "+1-555-0199",
    "password": "mypassword123",
    "password_confirmation": "mypassword123"
  }'

# 2. Login
curl -X POST http://localhost:8000/api/v1/login \
  -H "Content-Type: application/json" \
  -d '{
    "email": "jane@example.com",
    "password": "mypassword123"
  }'

# 3. Use token (replace {token} with actual token from step 2)
curl -X GET http://localhost:8000/api/v1/me \
  -H "Authorization: Bearer {token}"
```

## Related Documentation

- `docs/AUTHENTICATION.md` - Complete authentication guide
- `docs/CUSTOMER_REGISTRATION_CHANGES.md` - Detailed implementation changes
- `docs/openapi.yaml` - Full OpenAPI 3.1 specification
