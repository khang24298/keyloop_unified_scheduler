# Customer Registration Changes

## Summary

Updated customer registration to create both a User account (for authentication) and a Customer profile (for business data), enabling customers to login after registration.

## Changes Made

### 1. Database Schema

**New Migration**: `2026_03_22_045445_add_user_id_to_customers_table.php`

- Added `user_id` foreign key to `customers` table
- Links Customer profile to User account
- Cascade delete: when User is deleted, Customer is also deleted
- Unique constraint: one User can have only one Customer profile

### 2. Customer Registration Request

**Updated**: `app/Http/Requests/Customer/StoreCustomerRequest.php`

Added password fields:

```php
'password' => ['required', 'string', 'min:8', 'confirmed'],
'password_confirmation' => // automatically validated by 'confirmed' rule
```

Email validation now checks uniqueness in both `customers` and `users` tables.

### 3. Customer Service

**Updated**: `app/Services/Domain/Customer/CustomerService.php`

Registration now creates both User and Customer in a database transaction:

```php
public function register(array $data): Customer
{
    return DB::transaction(function () use ($data) {
        // 1. Create User account
        $user = User::create([
            'name' => "{$data['first_name']} {$data['last_name']}",
            'email' => $data['email'],
            'password' => bcrypt($data['password']),
            'role' => 'customer',
        ]);

        // 2. Create Customer profile linked to User
        $customer = Customer::create([
            'user_id' => $user->id,
            'first_name' => $data['first_name'],
            'last_name' => $data['last_name'],
            'email' => $data['email'],
            'phone' => $data['phone'],
        ]);

        return $customer;
    });
}
```

### 4. Model Relationships

**Updated**: `app/Models/Customer.php`

```php
public function user(): BelongsTo
{
    return $this->belongsTo(User::class);
}
```

**Updated**: `app/Models/User.php`

```php
public function customer(): HasOne
{
    return $this->hasOne(Customer::class);
}
```

### 5. Authentication Endpoints

**New**: `app/Http/Controllers/Api/V1/AuthController.php`

Added three endpoints:

- `POST /api/v1/login` - Login and get Bearer token
- `POST /api/v1/logout` - Revoke current token
- `GET /api/v1/me` - Get authenticated user info

### 6. Exception Handling

**Updated**: `bootstrap/app.php`

Added handler for `AuthenticationException` to return proper 401 responses.

### 7. Tests

**Updated**: `tests/Feature/Customer/CustomerApiTest.php`

Added test cases:

- Password is required
- Password must be confirmed
- Password minimum 8 characters
- Registered customer can login
- User account is created on registration

**New**: `tests/Feature/Auth/LoginTest.php`

Complete test suite for authentication endpoints (6 tests, all passing).

### 8. Documentation

**New**: `docs/AUTHENTICATION.md`

Comprehensive guide covering:

- Registration flow with password
- Login process
- Using Bearer tokens
- Complete cURL examples
- Error responses
- Security notes

## API Changes

### Before

**POST /api/v1/customers**

```json
{
    "first_name": "John",
    "last_name": "Doe",
    "email": "john@example.com",
    "phone": "+1-555-0123"
}
```

**Problem**: Customer created but cannot login (no User account).

### After

**POST /api/v1/customers**

```json
{
    "first_name": "John",
    "last_name": "Doe",
    "email": "john@example.com",
    "phone": "+1-555-0123",
    "password": "securepassword123",
    "password_confirmation": "securepassword123"
}
```

**Result**: Both Customer profile and User account created. Customer can now login.

## Migration Instructions

### For Fresh Installations

```bash
make migrate-fresh
```

The new migration will be applied automatically.

### For Existing Databases

```bash
# Run the new migration
php artisan migrate

# Existing customers without user accounts will need to be handled manually
# Option 1: Create user accounts for existing customers
# Option 2: Have customers re-register
```

**Note**: Existing customers in the database will have `user_id = NULL` and won't be able to login until a User account is created for them.

## Testing

Run all tests:

```bash
php artisan test
```

Run specific test suites:

```bash
php artisan test tests/Feature/Customer/CustomerApiTest.php
php artisan test tests/Feature/Auth/LoginTest.php
```

## Complete Registration & Login Flow

```bash
# 1. Register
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
TOKEN=$(curl -s -X POST http://localhost:8000/api/v1/login \
  -H "Content-Type: application/json" \
  -d '{"email":"jane@example.com","password":"mypassword123"}' \
  | jq -r '.data.token')

# 3. Access protected endpoints
curl -X GET http://localhost:8000/api/v1/me \
  -H "Authorization: Bearer $TOKEN"
```

## Security Considerations

- Passwords are hashed using bcrypt (Laravel default)
- Password minimum length: 8 characters
- Password confirmation required to prevent typos
- Email uniqueness enforced across both tables
- Transaction ensures atomicity (both User and Customer created or neither)
- Bearer tokens for API authentication
- Rate limiting on registration and login endpoints (60 req/min)

## Breaking Changes

⚠️ **Breaking Change**: Customer registration now requires `password` and `password_confirmation` fields.

Clients must update their registration requests to include these fields.

## Backward Compatibility

The API maintains backward compatibility for:

- Customer profile retrieval (GET /api/v1/customers/{uuid})
- Customer profile updates (PATCH /api/v1/customers/{uuid})
- All other existing endpoints

Only the registration endpoint (POST /api/v1/customers) has breaking changes.
