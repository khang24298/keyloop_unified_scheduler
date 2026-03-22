# Design Document: Customer Domain API

## Overview

The Customer Domain API provides RESTful endpoints for customer registration, profile management, and retrieval within the Keyloop Service Scheduler. This domain handles customer lifecycle operations with validation, caching, and authorization controls. Customers are the primary actors who book service appointments for their vehicles. The API enforces email uniqueness, supports soft deletes, and ensures customers can only access their own profiles while service advisors have full access.

## Architecture

```mermaid
graph TD
    Client[API Client] -->|POST /api/v1/customers| RegisterEndpoint[CustomerController::store]
    Client -->|GET /api/v1/customers/:uuid| GetEndpoint[CustomerController::show]
    Client -->|PATCH /api/v1/customers/:uuid| UpdateEndpoint[CustomerController::update]

    RegisterEndpoint -->|validates| StoreRequest[StoreCustomerRequest]
    UpdateEndpoint -->|validates| UpdateRequest[UpdateCustomerRequest]

    StoreRequest -->|calls| RegisterService[CustomerService::register]
    GetEndpoint -->|calls| FindService[CustomerService::findByUuid]
    UpdateRequest -->|calls| UpdateService[CustomerService::update]

    RegisterService -->|creates| CustomerModel[(Customer Model)]
    FindService -->|reads from| Cache[Redis Cache]
    UpdateService -->|updates & invalidates| CustomerModel
    UpdateService -->|invalidates| Cache

    Cache -->|cache miss| CustomerModel
    CustomerModel -->|persists to| Database[(MySQL customers table)]
```

````

## Sequence Diagrams

### Customer Registration Flow

```mermaid
sequenceDiagram
    participant Client
    participant Middleware
    participant StoreRequest
    participant Controller
    participant Service
    participant Model
    participant Database

    Client->>Middleware: POST /api/v1/customers
    Middleware->>StoreRequest: Validate input
    alt Validation fails
        StoreRequest-->>Client: 422 Validation Error
    end
    StoreRequest->>Controller: store(validated data)
    Controller->>Service: register(data)
    Service->>Model: create(uuid, first_name, last_name, email, phone)
    Model->>Database: INSERT INTO customers
    alt Email already exists
        Database-->>Client: 422 Email already taken
    end
    Database-->>Model: Customer record
    Model-->>Service: Customer instance
    Service-->>Controller: Customer instance
    Controller-->>Client: 201 CustomerResource
````

````

### Customer Retrieval Flow (with Cache)

```mermaid
sequenceDiagram
    participant Client
    participant Middleware
    participant Controller
    participant Service
    participant Cache
    participant Model
    participant Database

    Client->>Middleware: GET /api/v1/customers/:uuid
    Middleware->>Controller: show(uuid)
    Controller->>Service: findByUuid(uuid)
    Service->>Cache: get("customer:{uuid}")
    alt Cache hit
        Cache-->>Service: Customer data
    else Cache miss
        Service->>Model: where('uuid', uuid)->firstOrFail()
        Model->>Database: SELECT * FROM customers WHERE uuid = ?
        alt Customer not found
            Database-->>Client: 404 Not Found
        end
        Database-->>Model: Customer record
        Model-->>Service: Customer instance
        Service->>Cache: put("customer:{uuid}", data, 300s)
    end
    Service-->>Controller: Customer instance
    Controller-->>Client: 200 CustomerResource
````

### Customer Update Flow

```mermaid
sequenceDiagram
    participant Client
    participant Middleware
    participant UpdateRequest
    participant Controller
    participant Service
    participant Model
    participant Cache
    participant Database

    Client->>Middleware: PATCH /api/v1/customers/:uuid
    Middleware->>UpdateRequest: Validate input
    alt Validation fails
        UpdateRequest-->>Client: 422 Validation Error
    end
    UpdateRequest->>Controller: update(validated data, uuid)
    Controller->>Service: update(customer, data)
    Service->>Model: update(first_name, last_name, phone)
    Model->>Database: UPDATE customers SET ... WHERE id = ?
    Database-->>Model: Updated record
    Service->>Cache: forget("customer:{uuid}")
    Model-->>Service: Fresh customer instance
    Service-->>Controller: Customer instance
    Controller-->>Client: 200 CustomerResource
```

## Components and Interfaces

### Component 1: CustomerController

**Purpose**: Thin HTTP layer that delegates to CustomerService and transforms responses

**Interface**:

```php
class CustomerController extends Controller
{
    public function __construct(private CustomerService $service) {}

    public function store(StoreCustomerRequest $request): JsonResponse
    public function show(string $uuid): JsonResponse
    public function update(UpdateCustomerRequest $request, string $uuid): JsonResponse
}
```

**Responsibilities**:

- Receive validated HTTP requests
- Delegate business logic to CustomerService
- Transform domain models to API resources
- Return appropriate HTTP status codes

### Component 2: CustomerService

**Purpose**: Encapsulates all customer domain business logic

**Interface**:

```php
class CustomerService
{
    private const CACHE_TTL = 300;

    public function register(array $data): Customer
    public function update(Customer $customer, array $data): Customer
    public function findByUuid(string $uuid): Customer
}
```

**Responsibilities**:

- Customer registration with UUID generation
- Customer profile updates (excluding email)
- Customer retrieval with caching
- Cache invalidation on mutations

### Component 3: StoreCustomerRequest

**Purpose**: Validates customer registration input

**Interface**:

```php
class StoreCustomerRequest extends FormRequest
{
    public function authorize(): bool
    public function rules(): array
}
```

**Responsibilities**:

- Validate required fields (first_name, last_name, email, phone)
- Enforce email uniqueness
- Enforce field length constraints
- Return 422 with field-level errors on failure

### Component 4: UpdateCustomerRequest

**Purpose**: Validates customer update input and enforces authorization

**Interface**:

```php
class UpdateCustomerRequest extends FormRequest
{
    public function authorize(): bool
    public function rules(): array
}
```

**Responsibilities**:

- Validate optional fields (first_name, last_name, phone)
- Prevent email updates
- Enforce authorization (customer can only update own profile)
- Service advisors can update any customer

### Component 5: CustomerResource

**Purpose**: Transforms Customer model to JSON API response

**Interface**:

```php
class CustomerResource extends JsonResource
{
    public function toArray(Request $request): array
}
```

**Responsibilities**:

- Expose only public fields (uuid, first_name, last_name, email, phone, timestamps)
- Hide internal ID
- Format timestamps as ISO 8601
- Provide consistent response structure

## Data Models

### Customer Model

```php
class Customer extends Model
{
    use HasFactory, HasUuid, SoftDeletes;

    protected $fillable = [
        'uuid',
        'first_name',
        'last_name',
        'email',
        'phone',
    ];

    protected $hidden = ['id'];

    // Relationships
    public function preferences(): HasMany
    public function vehicles(): HasMany
    public function appointments(): HasMany

    // Accessors
    public function getFullNameAttribute(): string
}
```

**Validation Rules**:

- `first_name`: required, string, max 100 characters
- `last_name`: required, string, max 100 characters
- `email`: required, valid email format, unique in customers table, max 255 characters
- `phone`: required, string, max 30 characters
- `uuid`: auto-generated, CHAR(36), unique

**Database Constraints**:

- UNIQUE constraint on `email`
- UNIQUE constraint on `uuid`
- Index on `email` for fast lookups
- Soft delete support via `deleted_at`

## Main Algorithm/Workflow

### Customer Registration Algorithm

```php
ALGORITHM registerCustomer(data)
INPUT: data = {first_name, last_name, email, phone}
OUTPUT: customer of type Customer

BEGIN
  // Precondition: data is validated by StoreCustomerRequest
  ASSERT data.first_name IS NOT EMPTY
  ASSERT data.last_name IS NOT EMPTY
  ASSERT data.email IS VALID EMAIL FORMAT
  ASSERT data.email IS UNIQUE IN customers TABLE
  ASSERT data.phone IS NOT EMPTY

  // Generate UUID
  uuid ← generateUUID()

  // Create customer record
  customer ← Customer.create({
    uuid: uuid,
    first_name: data.first_name,
    last_name: data.last_name,
    email: data.email,
    phone: data.phone
  })

  // Postcondition: customer exists in database
  ASSERT customer.id IS NOT NULL
  ASSERT customer.uuid EQUALS uuid
  ASSERT customer.email EQUALS data.email

  RETURN customer
END
```

**Preconditions**:

- Input data is validated (non-empty required fields, valid email format)
- Email does not exist in customers table (enforced by DB unique constraint)
- Database connection is available

**Postconditions**:

- Customer record created in database with auto-generated UUID
- Customer has valid timestamps (created_at, updated_at)
- Customer is retrievable by UUID
- Email uniqueness maintained

### Customer Retrieval Algorithm

```php
ALGORITHM findCustomerByUuid(uuid)
INPUT: uuid of type string (CHAR 36)
OUTPUT: customer of type Customer

BEGIN
  // Precondition: uuid is valid format
  ASSERT uuid MATCHES UUID_FORMAT

  // Check cache first
  cacheKey ← "customer:" + uuid
  cachedCustomer ← Cache.get(cacheKey)

  IF cachedCustomer IS NOT NULL THEN
    RETURN cachedCustomer
  END IF

  // Cache miss - query database
  customer ← Customer.where('uuid', uuid)
                     .whereNull('deleted_at')
                     .firstOrFail()

  // Store in cache with TTL
  Cache.put(cacheKey, customer, 300)

  // Postcondition: customer exists and is not soft-deleted
  ASSERT customer IS NOT NULL
  ASSERT customer.deleted_at IS NULL

  RETURN customer
END

EXCEPTION ModelNotFoundException
  RETURN 404 RFC 7807 Response
END EXCEPTION
```

**Preconditions**:

- UUID is valid format (36 characters)
- Redis cache is available (degrades gracefully if not)

**Postconditions**:

- Returns customer if found and not soft-deleted
- Customer data cached for 300 seconds
- Throws ModelNotFoundException if not found (converted to 404)

**Loop Invariants**: N/A (no loops)

### Customer Update Algorithm

```php
ALGORITHM updateCustomer(customer, data)
INPUT: customer of type Customer, data = {first_name?, last_name?, phone?}
OUTPUT: updatedCustomer of type Customer

BEGIN
  // Precondition: customer exists and is not soft-deleted
  ASSERT customer.id IS NOT NULL
  ASSERT customer.deleted_at IS NULL
  ASSERT data IS VALIDATED

  // Filter out null values and email field
  updateData ← {}

  IF data.first_name IS NOT NULL THEN
    updateData.first_name ← data.first_name
  END IF

  IF data.last_name IS NOT NULL THEN
    updateData.last_name ← data.last_name
  END IF

  IF data.phone IS NOT NULL THEN
    updateData.phone ← data.phone
  END IF

  // Email is NEVER updatable (ignored if present)

  // Update customer record
  customer.update(updateData)

  // Invalidate cache
  cacheKey ← "customer:" + customer.uuid
  Cache.forget(cacheKey)

  // Refresh customer from database
  updatedCustomer ← customer.fresh()

  // Postcondition: customer updated and cache invalidated
  ASSERT updatedCustomer.updated_at > customer.updated_at
  ASSERT Cache.has(cacheKey) IS FALSE

  RETURN updatedCustomer
END
```

**Preconditions**:

- Customer exists in database
- Customer is not soft-deleted
- Update data is validated (optional fields)
- Authorized user (customer owns record OR user is service_advisor)

**Postconditions**:

- Customer record updated with new values
- `updated_at` timestamp refreshed
- Cache invalidated for customer UUID
- Email remains unchanged (immutable after registration)
- Returns fresh customer instance from database

**Loop Invariants**: N/A (no loops)

## Key Functions with Formal Specifications

### Function 1: CustomerService::register()

```php
public function register(array $data): Customer
```

**Preconditions:**

- `$data['first_name']` is non-empty string, max 100 chars
- `$data['last_name']` is non-empty string, max 100 chars
- `$data['email']` is valid email format, unique in database, max 255 chars
- `$data['phone']` is non-empty string, max 30 chars
- Database connection is available

**Postconditions:**

- Returns Customer instance with auto-generated UUID
- Customer persisted to database with all provided fields
- `created_at` and `updated_at` timestamps set
- Customer is immediately retrievable by UUID
- No cache entry created (cache-aside pattern - lazy load on first read)

**Exceptions:**

- `QueryException` if email uniqueness constraint violated (caught by exception handler → 422)
- `PDOException` if database connection fails (caught by exception handler → 500)

### Function 2: CustomerService::findByUuid()

```php
public function findByUuid(string $uuid): Customer
```

**Preconditions:**

- `$uuid` is valid UUID format (36 characters)
- Redis cache is available (optional - degrades gracefully)

**Postconditions:**

- Returns Customer instance if found and not soft-deleted
- Customer data cached with key `customer:{uuid}` for 300 seconds
- Subsequent calls within TTL served from cache (no DB query)

**Exceptions:**

- `ModelNotFoundException` if customer not found or soft-deleted (caught by exception handler → 404)

**Loop Invariants:** N/A

### Function 3: CustomerService::update()

```php
public function update(Customer $customer, array $data): Customer
```

**Preconditions:**

- `$customer` is valid Customer instance (not soft-deleted)
- `$data` contains only validated optional fields: `first_name`, `last_name`, `phone`
- `$data` does NOT contain `email` field (filtered out if present)
- User is authorized (owns customer record OR has service_advisor role)

**Postconditions:**

- Customer record updated with provided fields
- Fields not in `$data` remain unchanged
- `updated_at` timestamp refreshed
- Cache entry `customer:{uuid}` invalidated
- Returns fresh Customer instance from database

**Exceptions:**

- `ModelNotFoundException` if customer was soft-deleted during update
- `QueryException` if database constraint violated

**Loop Invariants:** N/A

### Function 4: StoreCustomerRequest::authorize()

```php
public function authorize(): bool
```

**Preconditions:**

- HTTP request context available
- User may or may not be authenticated

**Postconditions:**

- Returns `true` (registration is public - no authentication required)
- Always allows request to proceed to validation

**Note**: Customer registration is intentionally public to allow new customer sign-ups. Authentication is enforced on update/retrieval endpoints.

### Function 5: UpdateCustomerRequest::authorize()

```php
public function authorize(): bool
```

**Preconditions:**

- User is authenticated (enforced by Sanctum middleware)
- Route parameter `uuid` is available
- User has `role` attribute (`customer` or `service_advisor`)

**Postconditions:**

- Returns `true` if user is service_advisor (can update any customer)
- Returns `true` if user is customer AND route UUID matches authenticated user's customer UUID
- Returns `false` otherwise (triggers 403 Forbidden)

**Authorization Logic:**

```php
IF user.role EQUALS 'service_advisor' THEN
  RETURN true
ELSE IF user.role EQUALS 'customer' AND route.uuid EQUALS user.customer.uuid THEN
  RETURN true
ELSE
  RETURN false
END IF
```

## Example Usage

### Example 1: Register New Customer

```php
// Request
POST /api/v1/customers
Content-Type: application/json

{
  "first_name": "John",
  "last_name": "Doe",
  "email": "john.doe@example.com",
  "phone": "+1-555-0123"
}

// Response: 201 Created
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

### Example 2: Get Customer Profile

```php
// Request
GET /api/v1/customers/a3f2c8e1-4b5d-4c9a-8f7e-1a2b3c4d5e6f
Authorization: Bearer {token}

// Response: 200 OK (from cache on subsequent calls)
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

### Example 3: Update Customer Profile

```php
// Request
PATCH /api/v1/customers/a3f2c8e1-4b5d-4c9a-8f7e-1a2b3c4d5e6f
Authorization: Bearer {token}
Content-Type: application/json

{
  "first_name": "Jonathan",
  "phone": "+1-555-9999"
}

// Response: 200 OK
{
  "data": {
    "uuid": "a3f2c8e1-4b5d-4c9a-8f7e-1a2b3c4d5e6f",
    "first_name": "Jonathan",
    "last_name": "Doe",
    "email": "john.doe@example.com",
    "phone": "+1-555-9999",
    "created_at": "2025-06-15T10:30:00Z",
    "updated_at": "2025-06-15T14:22:00Z"
  }
}
```

### Example 4: Validation Error - Duplicate Email

```php
// Request
POST /api/v1/customers
Content-Type: application/json

{
  "first_name": "Jane",
  "last_name": "Smith",
  "email": "john.doe@example.com",
  "phone": "+1-555-0456"
}

// Response: 422 Unprocessable Entity
{
  "type": "https://api.unified-scheduler.com/errors/validation",
  "title": "Validation Error",
  "status": 422,
  "detail": "The given data was invalid.",
  "errors": {
    "email": [
      "The email has already been taken."
    ]
  }
}
```

### Example 5: Authorization Error - Customer Accessing Another Profile

```php
// Request (customer A trying to access customer B's profile)
GET /api/v1/customers/b4e3d9f2-5c6e-4d0b-9g8f-2b3c4d5e6f7g
Authorization: Bearer {customer_a_token}

// Response: 403 Forbidden
{
  "type": "https://api.unified-scheduler.com/errors/forbidden",
  "title": "Forbidden",
  "status": 403,
  "detail": "You do not have permission to access this resource."
}
```

### Example 6: Not Found Error

```php
// Request
GET /api/v1/customers/invalid-uuid-does-not-exist
Authorization: Bearer {token}

// Response: 404 Not Found
{
  "type": "https://api.unified-scheduler.com/errors/not-found",
  "title": "Not Found",
  "status": 404,
  "detail": "The requested resource was not found."
}
```

## Correctness Properties

### Property 1: Email Uniqueness

```php
∀ c1, c2 ∈ Customers: c1.email = c2.email ⟹ c1.id = c2.id
```

No two distinct customers can have the same email address.

### Property 2: UUID Uniqueness

```php
∀ c1, c2 ∈ Customers: c1.uuid = c2.uuid ⟹ c1.id = c2.id
```

Every customer has a unique UUID identifier.

### Property 3: Email Immutability

```php
∀ c ∈ Customers, ∀ t1, t2 where t2 > t1:
  c.email_at(t1) = c.email_at(t2)
```

Once a customer is registered, their email address never changes.

### Property 4: Soft Delete Invisibility

```php
∀ c ∈ Customers: c.deleted_at ≠ NULL ⟹ findByUuid(c.uuid) throws ModelNotFoundException
```

Soft-deleted customers are not retrievable via API.

### Property 5: Cache Consistency

```php
∀ c ∈ Customers: update(c, data) ⟹ Cache.has("customer:" + c.uuid) = false
```

After any update operation, the customer's cache entry is invalidated.

### Property 6: Authorization Boundary

```php
∀ customer_user u, ∀ c ∈ Customers:
  u.can_access(c) ⟺ (u.customer_id = c.id)

∀ service_advisor_user u, ∀ c ∈ Customers:
  u.can_access(c) = true
```

Customers can only access their own records; service advisors can access all.

### Property 7: Required Fields Completeness

```php
∀ c ∈ Customers:
  c.first_name ≠ NULL ∧
  c.last_name ≠ NULL ∧
  c.email ≠ NULL ∧
  c.phone ≠ NULL
```

All customers have complete required fields (enforced at validation layer).

### Property 8: Timestamp Monotonicity

```php
∀ c ∈ Customers:
  c.created_at ≤ c.updated_at
```

A customer's updated_at timestamp is always greater than or equal to created_at.

## Error Handling

### Error Scenario 1: Duplicate Email Registration

**Condition**: User attempts to register with an email that already exists in the database

**Response**: 422 Unprocessable Entity with RFC 7807 format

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

**Recovery**: User must provide a different email address

### Error Scenario 2: Customer Not Found

**Condition**: Request for non-existent UUID or soft-deleted customer

**Response**: 404 Not Found with RFC 7807 format

```json
{
    "type": "https://api.unified-scheduler.com/errors/not-found",
    "title": "Not Found",
    "status": 404,
    "detail": "The requested resource was not found."
}
```

**Recovery**: Client should verify UUID and handle gracefully (e.g., redirect to customer list)

### Error Scenario 3: Unauthorized Access

**Condition**: Customer attempts to access another customer's profile

**Response**: 403 Forbidden with RFC 7807 format

```json
{
    "type": "https://api.unified-scheduler.com/errors/forbidden",
    "title": "Forbidden",
    "status": 403,
    "detail": "You do not have permission to access this resource."
}
```

**Recovery**: Client should only request authenticated user's own resources

### Error Scenario 4: Missing Authentication

**Condition**: Request to protected endpoint without Bearer token

**Response**: 401 Unauthorized with RFC 7807 format

```json
{
    "type": "https://api.unified-scheduler.com/errors/unauthorized",
    "title": "Unauthorized",
    "status": 401,
    "detail": "Authentication is required to access this resource."
}
```

**Recovery**: Client must authenticate and include valid Bearer token

### Error Scenario 5: Validation Failure

**Condition**: Invalid input data (e.g., missing required field, invalid email format)

**Response**: 422 Unprocessable Entity with field-level errors

```json
{
    "type": "https://api.unified-scheduler.com/errors/validation",
    "title": "Validation Error",
    "status": 422,
    "detail": "The given data was invalid.",
    "errors": {
        "first_name": ["The first name field is required."],
        "email": ["The email must be a valid email address."]
    }
}
```

**Recovery**: Client corrects input and resubmits request

### Error Scenario 6: Cache Unavailable

**Condition**: Redis cache is down or unreachable

**Response**: No error to client - system degrades gracefully

**Behavior**:

- `findByUuid()` falls back to direct database query
- Update operations skip cache invalidation
- System continues to function with reduced performance

**Recovery**: Automatic - cache operations are non-blocking

## Testing Strategy

### Unit Testing Approach

**Target**: Service layer methods in isolation

**Key Test Cases**:

1. **CustomerService::register()**
    - Valid data creates customer with UUID
    - UUID is unique across multiple registrations
    - All fields persisted correctly
    - Timestamps set automatically

2. **CustomerService::findByUuid()**
    - First call queries database
    - Second call hits cache (assert no DB query)
    - Non-existent UUID throws ModelNotFoundException
    - Soft-deleted customer throws ModelNotFoundException

3. **CustomerService::update()**
    - Updates only provided fields
    - Email field ignored if present
    - Cache invalidated after update
    - Returns fresh instance with updated timestamp

**Coverage Goal**: 100% of service methods

### Property-Based Testing Approach

**Property Test Library**: PHPUnit with custom generators

**Property Tests**:

1. **Email Uniqueness Property**
    - Generate N random customer registrations
    - Assert all emails are unique in database
    - Attempt duplicate email → assert 422 response

2. **UUID Format Property**
    - Generate M customer registrations
    - Assert all UUIDs match regex: `^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$`
    - Assert all UUIDs are unique

3. **Cache Invalidation Property**
    - For any customer update operation
    - Assert cache key does not exist immediately after update
    - Assert subsequent read repopulates cache

4. **Authorization Property**
    - For any customer UUID and authenticated user
    - If user.role = 'customer' AND user.customer_uuid ≠ target_uuid → assert 403
    - If user.role = 'service_advisor' → assert 200

### Integration Testing Approach

**Target**: Full HTTP request/response cycle through all layers

**Key Test Cases**:

1. **POST /api/v1/customers**
    - Valid payload → 201 with CustomerResource
    - Missing required field → 422 with field error
    - Invalid email format → 422
    - Duplicate email → 422
    - Response excludes internal `id` field

2. **GET /api/v1/customers/{uuid}**
    - Valid UUID → 200 with CustomerResource
    - Non-existent UUID → 404 RFC 7807
    - Soft-deleted customer → 404
    - Customer accessing own profile → 200
    - Customer accessing other profile → 403
    - Service advisor accessing any profile → 200

3. **PATCH /api/v1/customers/{uuid}**
    - Valid update → 200 with updated data
    - Email in payload → ignored (not updated)
    - Partial update → only specified fields changed
    - Customer updating own profile → 200
    - Customer updating other profile → 403
    - Service advisor updating any profile → 200

4. **Concurrent Registration**
    - Two simultaneous registrations with same email
    - Assert exactly one succeeds (201)
    - Assert other fails (422)

**Coverage Goal**: All API endpoints with success and error paths

## Performance Considerations

### Cache Strategy

- **TTL**: 300 seconds (5 minutes) for customer data
- **Rationale**: Customer profiles change infrequently; 5-minute staleness acceptable
- **Invalidation**: Eager invalidation on update to prevent stale reads
- **Key Pattern**: `customer:{uuid}` for simple lookups

### Database Indexes

- **email**: UNIQUE index for fast duplicate detection and login lookups
- **uuid**: UNIQUE index for primary API access pattern
- **deleted_at**: Implicit index via soft delete queries

### Query Optimization

- **Single Query Retrieval**: `findByUuid()` uses single SELECT with WHERE clause
- **No N+1 Queries**: Customer resource does not eager-load relationships by default
- **Soft Delete Scope**: Automatically applied via Eloquent global scope

### Expected Performance

- **Registration**: < 100ms (single INSERT)
- **Retrieval (cache hit)**: < 10ms (Redis GET)
- **Retrieval (cache miss)**: < 50ms (MySQL SELECT + Redis SET)
- **Update**: < 100ms (MySQL UPDATE + Redis DELETE)

### Scalability Considerations

- **Read-Heavy Workload**: Cache absorbs 90%+ of read traffic
- **Write Scalability**: Single-table writes scale linearly
- **Horizontal Scaling**: Stateless service layer supports multiple app instances
- **Cache Eviction**: LRU policy ensures hot customers stay cached

## Security Considerations

### Authentication

- **Mechanism**: Laravel Sanctum Bearer tokens
- **Scope**: All endpoints except POST /customers require authentication
- **Token Validation**: Middleware validates token before controller execution

### Authorization

- **Role-Based Access Control**:
    - `customer` role: Can only access own profile (GET, PATCH)
    - `service_advisor` role: Can access all customer profiles
- **Enforcement**: `UpdateCustomerRequest::authorize()` method
- **Bypass Prevention**: Authorization checked before validation to prevent information leakage

### Input Validation

- **SQL Injection**: Prevented by Eloquent parameterized queries
- **XSS**: `SanitizeRequestInput` middleware strips HTML tags
- **Email Validation**: Laravel's `email` rule validates format
- **Length Limits**: Max lengths enforced at validation layer match database constraints

### Data Privacy

- **PII Protection**: Customer data (email, phone) only accessible to authorized users
- **Soft Deletes**: Deleted customers remain in database but inaccessible via API
- **No ID Exposure**: Internal integer IDs hidden; only UUIDs exposed
- **Audit Trail**: Timestamps provide basic audit capability

### Rate Limiting

- **Unauthenticated**: 60 requests/minute per IP (registration endpoint)
- **Authenticated**: 300 requests/minute per user (profile access)
- **Prevents**: Brute force attacks, email enumeration, DoS

## Dependencies

### Internal Dependencies

- `app/Models/Customer.php` - Eloquent model
- `app/Traits/HasUuid.php` - UUID generation trait
- `app/Http/Middleware/RoleMiddleware.php` - Authorization
- `bootstrap/app.php` - Global exception handling

### External Dependencies

- **Laravel Framework 13.x**: Core framework
- **Laravel Sanctum**: Authentication
- **Predis**: Redis client for caching
- **MySQL 8.0**: Primary data store
- **Redis 7.x**: Cache layer

### Database Schema Dependencies

- `customers` table must exist with correct schema
- `users` table must exist with `role` column for authentication
- `personal_access_tokens` table for Sanctum tokens

### Configuration Dependencies

- `config/cache.php`: Redis connection configured
- `config/database.php`: MySQL connection configured
- `config/sanctum.php`: Token expiration and middleware settings
- `.env`: Database credentials, Redis host, APP_KEY
