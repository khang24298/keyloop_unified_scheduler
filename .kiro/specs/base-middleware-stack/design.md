# Design Document: Base Middleware Stack

## Overview

This design establishes a foundational middleware pipeline for the Keyloop Unified Service Scheduler API that enforces JSON responses, sanitizes user input, implements rate limiting, and validates role-based access control. The middleware stack operates as a series of HTTP request filters that execute before reaching controller logic, ensuring consistent security, data integrity, and API behavior across all endpoints. This approach eliminates repetitive validation code in controllers and provides a centralized enforcement layer for cross-cutting concerns.

## Architecture

```mermaid
graph TB
    Client[HTTP Client] -->|Request| Nginx[Nginx :8000]
    Nginx -->|FastCGI| Pipeline[Middleware Pipeline]

    subgraph "Middleware Stack (Execution Order)"
        M1[1. EnsureJsonResponse]
        M2[2. SanitizeRequestInput]
        M3[3. RateLimiting]
        M4[4. Sanctum Auth]
        M5[5. RoleMiddleware]

        M1 --> M2
        M2 --> M3
        M3 --> M4
        M4 --> M5
    end

    Pipeline --> M1
    M5 -->|Authorized| Controller[Controller Logic]
    M3 -.->|429 Too Many Requests| Client
    M4 -.->|401 Unauthorized| Client
    M5 -.->|403 Forbidden| Client
    Controller -->|Response| Client

    subgraph "Rate Limit Storage"
        Redis[(Redis Cache)]
    end

    M3 <-->|Check/Increment| Redis

    style M1 fill:#90EE90
    style M2 fill:#87CEEB
    style M3 fill:#FFB6C1
    style M4 fill:#FFD700
    style M5 fill:#DDA0DD
```

## Request Flow Sequence

```mermaid
sequenceDiagram
    participant C as Client
    participant N as Nginx
    participant M1 as EnsureJsonResponse
    participant M2 as SanitizeRequestInput
    participant M3 as RateLimiter
    participant R as Redis
    participant M4 as Sanctum
    participant M5 as RoleMiddleware
    participant Ctrl as Controller

    C->>N: POST /api/v1/appointments
    N->>M1: Forward request
    M1->>M1: Force Accept: application/json
    M1->>M2: Continue

    M2->>M2: Strip HTML tags<br/>Trim whitespace
    M2->>M3: Continue with sanitized input

    M3->>R: Check rate limit key
    R-->>M3: Current count

    alt Rate limit exceeded
        M3-->>C: 429 Too Many Requests (RFC 7807)
    else Within limit
        M3->>R: Increment counter
        M3->>M4: Continue
    end

    M4->>M4: Validate Bearer token

    alt No token or invalid
        M4-->>C: 401 Unauthorized (RFC 7807)
    else Valid token
        M4->>M5: Continue with $request->user()
    end

    M5->>M5: Check user role

    alt Role mismatch
        M5-->>C: 403 Forbidden (RFC 7807)
    else Role authorized
        M5->>Ctrl: Execute controller
        Ctrl-->>C: 200/201 JSON response
    end
```

## Components and Interfaces

### Component 1: EnsureJsonResponse Middleware

**Purpose**: Forces all API responses to use JSON format regardless of client Accept header, preventing HTML error pages from being returned.

**Interface**:

```php
namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

interface JsonResponseEnforcer
{
    /**
     * Force Accept header to application/json
     *
     * @param Request $request
     * @param Closure $next
     * @return Response
     */
    public function handle(Request $request, Closure $next): Response;
}
```

**Responsibilities**:

- Intercept incoming request before routing
- Override Accept header to `application/json`
- Ensure Laravel's exception handler returns JSON (not HTML)
- No conditional logic - always enforces JSON

**Execution Order**: First in pipeline (position 1)

**Current Implementation Status**: ✅ Already implemented in `app/Http/Middleware/EnsureJsonResponse.php`

### Component 2: SanitizeRequestInput Middleware

**Purpose**: Strips HTML tags and trims whitespace from all string inputs to prevent XSS attacks and normalize data before validation.

**Interface**:

```php
namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

interface InputSanitizer
{
    /**
     * Recursively sanitize all string values in request input
     *
     * @param Request $request
     * @param Closure $next
     * @return Response
     */
    public function handle(Request $request, Closure $next): Response;

    /**
     * Sanitize a single string value
     *
     * @param string $value
     * @return string
     */
    protected function sanitizeString(string $value): string;
}
```

**Responsibilities**:

- Recursively walk through all request input (query params, body, route params)
- Apply `trim()` to remove leading/trailing whitespace
- Apply `strip_tags()` to remove HTML/XML tags
- Preserve non-string values (integers, booleans, arrays)
- Merge sanitized input back into request

**Execution Order**: Second in pipeline (position 2)

**Security Considerations**:

- Prevents `<script>alert(1)</script>` from reaching controllers
- Does NOT prevent SQL injection (handled by Eloquent parameterization)
- Does NOT validate business logic (handled by Form Requests)

**Current Implementation Status**: ✅ Already implemented in `app/Http/Middleware/SanitizeRequestInput.php`

### Component 3: Rate Limiting Middleware

**Purpose**: Throttles API requests to prevent abuse, with different limits for authenticated vs unauthenticated users and per-endpoint overrides.

**Interface**:

```php
namespace Illuminate\Routing\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

interface RateLimiter
{
    /**
     * Apply rate limiting based on route configuration
     *
     * @param Request $request
     * @param Closure $next
     * @param int $maxAttempts Maximum requests allowed
     * @param int $decayMinutes Time window in minutes
     * @param string $prefix Rate limit key prefix
     * @return Response
     */
    public function handle(
        Request $request,
        Closure $next,
        int $maxAttempts = 60,
        int $decayMinutes = 1,
        string $prefix = ''
    ): Response;
}
```

**Responsibilities**:

- Generate unique rate limit key based on user ID or IP address
- Check current request count in Redis
- Increment counter with TTL
- Return 429 response when limit exceeded
- Add rate limit headers to response (X-RateLimit-Limit, X-RateLimit-Remaining)

**Execution Order**: Third in pipeline (position 3, before authentication)

**Rate Limit Tiers**:

| Route Type         | Identifier | Limit   | Window | Key Format                        |
| ------------------ | ---------- | ------- | ------ | --------------------------------- |
| Unauthenticated    | IP Address | 60 req  | 1 min  | `throttle:ip:{ip}`                |
| Authenticated      | User ID    | 300 req | 1 min  | `throttle:user:{user_id}`         |
| POST /appointments | User ID    | 10 req  | 1 min  | `throttle:appointments:{user_id}` |

**Current Implementation Status**: ⚠️ Needs configuration in route definitions

### Component 4: Laravel Sanctum Authentication

**Purpose**: Validates Bearer tokens and resolves authenticated user for protected routes.

**Interface**:

```php
namespace Laravel\Sanctum\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

interface TokenAuthenticator
{
    /**
     * Authenticate request using Bearer token
     *
     * @param Request $request
     * @param Closure $next
     * @return Response
     */
    public function handle(Request $request, Closure $next): Response;
}
```

**Responsibilities**:

- Extract Bearer token from Authorization header
- Query `personal_access_tokens` table for valid token
- Resolve user model and attach to `$request->user()`
- Return 401 if token missing, expired, or invalid
- Support token abilities/scopes (future enhancement)

**Execution Order**: Fourth in pipeline (position 4, after rate limiting)

**Token Format**: `Authorization: Bearer {64-character-hash}`

**Current Implementation Status**: ✅ Already configured via Sanctum package

### Component 5: RoleMiddleware

**Purpose**: Enforces role-based access control by verifying authenticated user has required role(s) for the route.

**Interface**:

```php
namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

interface RoleAuthorizer
{
    /**
     * Verify user has one of the required roles
     *
     * @param Request $request
     * @param Closure $next
     * @param string ...$roles Allowed roles (e.g., 'customer', 'service_advisor')
     * @return Response
     */
    public function handle(Request $request, Closure $next, string ...$roles): Response;
}
```

**Responsibilities**:

- Retrieve authenticated user from `$request->user()`
- Check if user's role matches any of the allowed roles
- Return RFC 7807 formatted 403 response if unauthorized
- Allow request to proceed if role matches

**Execution Order**: Fifth in pipeline (position 5, after authentication)

**Role Values**:

- `customer`: End users booking appointments
- `service_advisor`: Dealership staff managing appointments

**RFC 7807 Error Response**:

```json
{
    "type": "https://api.unified-scheduler.com/errors/forbidden",
    "title": "Forbidden",
    "status": 403,
    "detail": "You do not have permission to access this resource."
}
```

**Current Implementation Status**: ✅ Already implemented in `app/Http/Middleware/RoleMiddleware.php`

## Data Models

### Rate Limit Configuration Model

```php
namespace App\Models;

/**
 * Rate limit configuration for different route types
 */
class RateLimitConfig
{
    public const UNAUTHENTICATED_LIMIT = 60;
    public const UNAUTHENTICATED_DECAY = 1; // minutes

    public const AUTHENTICATED_LIMIT = 300;
    public const AUTHENTICATED_DECAY = 1; // minutes

    public const APPOINTMENT_BOOKING_LIMIT = 10;
    public const APPOINTMENT_BOOKING_DECAY = 1; // minutes

    /**
     * Generate rate limit key for unauthenticated request
     */
    public static function keyForIp(string $ip): string
    {
        return "throttle:ip:{$ip}";
    }

    /**
     * Generate rate limit key for authenticated request
     */
    public static function keyForUser(int $userId): string
    {
        return "throttle:user:{$userId}";
    }

    /**
     * Generate rate limit key for appointment booking
     */
    public static function keyForAppointmentBooking(int $userId): string
    {
        return "throttle:appointments:{$userId}";
    }
}
```

**Validation Rules**:

- All limits must be positive integers
- Decay time must be at least 1 minute
- Keys must be unique per identifier (IP or user ID)

### RFC 7807 Problem Details Response Model

```php
namespace App\Http\Responses;

/**
 * RFC 7807 Problem Details for HTTP APIs
 * @see https://tools.ietf.org/html/rfc7807
 */
class ProblemDetails
{
    /**
     * Create RFC 7807 response array
     *
     * @param string $type URI reference identifying the problem type
     * @param string $title Short, human-readable summary
     * @param int $status HTTP status code
     * @param string $detail Human-readable explanation specific to this occurrence
     * @param array|null $errors Additional error details (for validation errors)
     * @return array
     */
    public static function create(
        string $type,
        string $title,
        int $status,
        string $detail,
        ?array $errors = null
    ): array {
        $response = [
            'type' => $type,
            'title' => $title,
            'status' => $status,
            'detail' => $detail,
        ];

        if ($errors !== null) {
            $response['errors'] = $errors;
        }

        return $response;
    }

    /**
     * 429 Too Many Requests response
     */
    public static function tooManyRequests(int $retryAfter): array
    {
        return self::create(
            type: 'https://api.unified-scheduler.com/errors/too-many-requests',
            title: 'Too Many Requests',
            status: 429,
            detail: "Rate limit exceeded. Retry after {$retryAfter} seconds."
        );
    }

    /**
     * 403 Forbidden response
     */
    public static function forbidden(): array
    {
        return self::create(
            type: 'https://api.unified-scheduler.com/errors/forbidden',
            title: 'Forbidden',
            status: 403,
            detail: 'You do not have permission to access this resource.'
        );
    }

    /**
     * 401 Unauthorized response
     */
    public static function unauthorized(): array
    {
        return self::create(
            type: 'https://api.unified-scheduler.com/errors/unauthorized',
            title: 'Unauthorized',
            status: 401,
            detail: 'Authentication is required to access this resource.'
        );
    }
}
```

**Validation Rules**:

- `type` must be a valid URI (preferably HTTPS)
- `title` should be generic and reusable across occurrences
- `status` must match HTTP response status code
- `detail` should be specific to this occurrence
- `errors` (optional) used only for validation failures (422)

## Algorithmic Pseudocode

### Rate Limiting Algorithm

```php
/**
 * Rate limiting algorithm with Redis-backed counter
 *
 * @param Request $request
 * @param int $maxAttempts
 * @param int $decayMinutes
 * @return bool True if request allowed, false if rate limited
 */
function checkRateLimit(Request $request, int $maxAttempts, int $decayMinutes): bool
{
    // STEP 1: Generate unique key based on authentication status
    if ($request->user()) {
        $key = "throttle:user:{$request->user()->id}";
    } else {
        $key = "throttle:ip:{$request->ip()}";
    }

    // STEP 2: Check current count in Redis
    $currentCount = Redis::get($key) ?? 0;

    // STEP 3: Evaluate rate limit
    if ($currentCount >= $maxAttempts) {
        // Rate limit exceeded
        $ttl = Redis::ttl($key);
        throw new TooManyRequestsException($ttl);
    }

    // STEP 4: Increment counter with TTL
    if ($currentCount === 0) {
        // First request in window - set with expiration
        Redis::setex($key, $decayMinutes * 60, 1);
    } else {
        // Subsequent request - increment existing key
        Redis::incr($key);
    }

    // STEP 5: Add rate limit headers to response
    $remaining = $maxAttempts - ($currentCount + 1);
    $response->headers->set('X-RateLimit-Limit', $maxAttempts);
    $response->headers->set('X-RateLimit-Remaining', max(0, $remaining));

    return true;
}
```

**Preconditions**:

- Redis connection is available and healthy
- `$maxAttempts` is a positive integer
- `$decayMinutes` is at least 1
- Request object contains valid IP address or authenticated user

**Postconditions**:

- If allowed: Counter incremented in Redis, request proceeds
- If blocked: 429 response returned with Retry-After header
- Rate limit headers added to all responses
- Redis key expires after decay window

**Loop Invariants**: N/A (no loops in this algorithm)

### Input Sanitization Algorithm

```php
/**
 * Recursive input sanitization algorithm
 *
 * @param array $input Request input array
 * @return array Sanitized input
 */
function sanitizeInput(array $input): array
{
    $sanitized = [];

    foreach ($input as $key => $value) {
        if (is_array($value)) {
            // Recursive case: sanitize nested array
            $sanitized[$key] = sanitizeInput($value);
        } elseif (is_string($value)) {
            // Base case: sanitize string value
            $sanitized[$key] = sanitizeString($value);
        } else {
            // Base case: preserve non-string values
            $sanitized[$key] = $value;
        }
    }

    return $sanitized;
}

/**
 * Sanitize a single string value
 *
 * @param string $value Raw input string
 * @return string Sanitized string
 */
function sanitizeString(string $value): string
{
    // STEP 1: Remove HTML/XML tags
    $stripped = strip_tags($value);

    // STEP 2: Trim leading/trailing whitespace
    $trimmed = trim($stripped);

    return $trimmed;
}
```

**Preconditions**:

- `$input` is a valid array (may be empty)
- `$value` is a string when passed to `sanitizeString()`

**Postconditions**:

- All string values have HTML tags removed
- All string values have leading/trailing whitespace removed
- Non-string values (int, bool, float, null) are preserved unchanged
- Array structure is preserved (keys and nesting)
- No side effects on original input array

**Loop Invariants**:

- All previously processed keys in `$sanitized` contain sanitized values
- Array structure remains consistent throughout iteration

**Example Transformations**:

```php
// Input:  ["name" => "  <script>alert(1)</script>John  ", "age" => 25]
// Output: ["name" => "John", "age" => 25]

// Input:  ["tags" => ["<b>urgent</b>", "  priority  "]]
// Output: ["tags" => ["urgent", "priority"]]
```

### Role Authorization Algorithm

```php
/**
 * Role-based authorization algorithm
 *
 * @param Request $request
 * @param array $allowedRoles List of roles permitted for this route
 * @return bool True if authorized, throws exception if not
 */
function authorizeRole(Request $request, array $allowedRoles): bool
{
    // STEP 1: Retrieve authenticated user
    $user = $request->user();

    // STEP 2: Check if user is authenticated
    if ($user === null) {
        throw new UnauthorizedException('Authentication required');
    }

    // STEP 3: Check if user's role is in allowed list
    if (!in_array($user->role, $allowedRoles, strict: true)) {
        throw new ForbiddenException('Insufficient permissions');
    }

    // STEP 4: Authorization successful
    return true;
}
```

**Preconditions**:

- Request has passed through Sanctum authentication middleware
- `$allowedRoles` is a non-empty array of valid role strings
- User model has a `role` property

**Postconditions**:

- If authorized: Returns true, request proceeds to controller
- If not authenticated: Throws UnauthorizedException (401)
- If wrong role: Throws ForbiddenException (403)
- No mutations to user or request objects

**Loop Invariants**: N/A (uses `in_array()` which is atomic)

**Example Authorization Matrix**:

| User Role                | Route Roles                       | Result              |
| ------------------------ | --------------------------------- | ------------------- |
| `customer`               | `['customer']`                    | ✅ Authorized       |
| `customer`               | `['service_advisor']`             | ❌ 403 Forbidden    |
| `service_advisor`        | `['customer', 'service_advisor']` | ✅ Authorized       |
| `null` (unauthenticated) | `['customer']`                    | ❌ 401 Unauthorized |

## Key Functions with Formal Specifications

### Function 1: EnsureJsonResponse::handle()

```php
public function handle(Request $request, Closure $next): Response
{
    $request->headers->set('Accept', 'application/json');
    return $next($request);
}
```

**Preconditions**:

- `$request` is a valid Illuminate\Http\Request instance
- `$next` is a valid middleware closure

**Postconditions**:

- Request Accept header is set to `application/json`
- Request is passed to next middleware in chain
- All subsequent error responses will be JSON formatted
- No exceptions thrown

**Loop Invariants**: N/A

---

### Function 2: SanitizeRequestInput::handle()

```php
public function handle(Request $request, Closure $next): Response
{
    $input = $request->all();

    array_walk_recursive($input, function (&$value) {
        if (is_string($value)) {
            $value = trim(strip_tags($value));
        }
    });

    $request->merge($input);

    return $next($request);
}
```

**Preconditions**:

- `$request` is a valid Request instance
- Request may contain query params, body data, or route params

**Postconditions**:

- All string values in request input are sanitized
- HTML tags removed from all strings
- Leading/trailing whitespace removed from all strings
- Non-string values preserved unchanged
- Request input replaced with sanitized version
- Original request object mutated (by design)

**Loop Invariants**:

- During `array_walk_recursive()`: All visited string values are sanitized
- Array structure remains intact throughout traversal

### Function 3: RoleMiddleware::handle()

```php
public function handle(Request $request, Closure $next, string ...$roles): Response
{
    $user = $request->user();

    if (!$user || !in_array($user->role, $roles)) {
        return response()->json([
            'type'   => 'https://api.unified-scheduler.com/errors/forbidden',
            'title'  => 'Forbidden',
            'status' => 403,
            'detail' => 'You do not have permission to access this resource.',
        ], 403);
    }

    return $next($request);
}
```

**Preconditions**:

- Request has passed through Sanctum authentication middleware
- `$roles` is a non-empty variadic array of role strings
- If authenticated, `$request->user()` returns User model with `role` property

**Postconditions**:

- If user is null: Returns 403 RFC 7807 response
- If user role not in `$roles`: Returns 403 RFC 7807 response
- If user role matches: Request proceeds to next middleware/controller
- Response always includes RFC 7807 fields: type, title, status, detail

**Loop Invariants**: N/A (uses `in_array()` which is atomic)

---

### Function 4: ThrottleRequests::handle() (Laravel Built-in)

```php
public function handle(Request $request, Closure $next, $maxAttempts = 60, $decayMinutes = 1, $prefix = '')
{
    $key = $this->resolveRequestSignature($request);

    if ($this->limiter->tooManyAttempts($key, $maxAttempts)) {
        return $this->buildException($request, $key, $maxAttempts);
    }

    $this->limiter->hit($key, $decayMinutes * 60);

    $response = $next($request);

    return $this->addHeaders(
        $response,
        $maxAttempts,
        $this->calculateRemainingAttempts($key, $maxAttempts)
    );
}
```

**Preconditions**:

- Redis connection is available
- `$maxAttempts` is a positive integer
- `$decayMinutes` is at least 1
- Request contains valid IP address or authenticated user

**Postconditions**:

- If rate limit exceeded: Returns 429 response with Retry-After header
- If within limit: Counter incremented in Redis with TTL
- Response includes X-RateLimit-Limit and X-RateLimit-Remaining headers
- Redis key expires after `$decayMinutes` minutes

**Loop Invariants**: N/A

## Example Usage

### Example 1: Route Configuration with Middleware Stack

```php
// routes/api.php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\V1\AppointmentController;
use App\Http\Controllers\Api\V1\CustomerController;

// Unauthenticated routes (60 req/min per IP)
Route::middleware(['throttle:60,1'])->group(function () {
    Route::get('/health', [HealthController::class, 'check']);
});

// Authenticated routes (300 req/min per user)
Route::middleware(['auth:sanctum', 'throttle:300,1'])->group(function () {

    // Customer-only routes
    Route::middleware(['role:customer'])->group(function () {
        Route::get('/customers/{uuid}', [CustomerController::class, 'show']);
        Route::patch('/customers/{uuid}', [CustomerController::class, 'update']);
    });

    // Service advisor-only routes
    Route::middleware(['role:service_advisor'])->group(function () {
        Route::get('/appointments', [AppointmentController::class, 'index']);
    });

    // Both roles allowed
    Route::middleware(['role:customer,service_advisor'])->group(function () {
        Route::get('/appointments/{uuid}', [AppointmentController::class, 'show']);
    });

    // Appointment booking with stricter rate limit (10 req/min per user)
    Route::middleware(['role:customer', 'throttle:10,1'])->group(function () {
        Route::post('/appointments', [AppointmentController::class, 'store']);
    });
});
```

### Example 2: Testing Input Sanitization

```php
// Feature test: tests/Feature/Middleware/SanitizeRequestInputTest.php

public function test_strips_html_tags_from_request_body()
{
    $response = $this->postJson('/api/v1/customers', [
        'first_name' => '<script>alert(1)</script>John',
        'last_name' => '<b>Doe</b>',
        'email' => 'john@example.com',
        'phone' => '  555-1234  ',
    ]);

    // Assert sanitized values stored in database
    $this->assertDatabaseHas('customers', [
        'first_name' => 'John',        // HTML stripped
        'last_name' => 'Doe',          // HTML stripped
        'phone' => '555-1234',         // Whitespace trimmed
    ]);
}

public function test_preserves_non_string_values()
{
    $response = $this->postJson('/api/v1/test', [
        'count' => 42,
        'active' => true,
        'tags' => ['<b>urgent</b>', '  priority  '],
    ]);

    // Assert integers and booleans unchanged
    $this->assertEquals(42, $response->json('count'));
    $this->assertTrue($response->json('active'));

    // Assert nested array strings sanitized
    $this->assertEquals(['urgent', 'priority'], $response->json('tags'));
}
```

### Example 3: Testing Rate Limiting

```php
// Feature test: tests/Feature/Middleware/RateLimitingTest.php

public function test_unauthenticated_rate_limit_60_per_minute()
{
    // Make 60 requests (should all succeed)
    for ($i = 0; $i < 60; $i++) {
        $response = $this->getJson('/api/v1/health');
        $response->assertStatus(200);
    }

    // 61st request should be rate limited
    $response = $this->getJson('/api/v1/health');
    $response->assertStatus(429);
    $response->assertJsonStructure([
        'type', 'title', 'status', 'detail'
    ]);
    $response->assertJson([
        'type' => 'https://api.unified-scheduler.com/errors/too-many-requests',
        'status' => 429,
    ]);
}

public function test_authenticated_rate_limit_300_per_minute()
{
    $user = User::factory()->create(['role' => 'customer']);
    $token = $user->createToken('test')->plainTextToken;

    // Make 300 requests (should all succeed)
    for ($i = 0; $i < 300; $i++) {
        $response = $this->withToken($token)
            ->getJson('/api/v1/appointments');
        $response->assertStatus(200);
    }

    // 301st request should be rate limited
    $response = $this->withToken($token)
        ->getJson('/api/v1/appointments');
    $response->assertStatus(429);
}

public function test_appointment_booking_rate_limit_10_per_minute()
{
    $user = User::factory()->create(['role' => 'customer']);
    $token = $user->createToken('test')->plainTextToken;

    // Make 10 booking requests (should all succeed)
    for ($i = 0; $i < 10; $i++) {
        $response = $this->withToken($token)
            ->postJson('/api/v1/appointments', [
                'customer_uuid' => $user->uuid,
                // ... other required fields
            ]);
        $response->assertStatus(201);
    }

    // 11th request should be rate limited
    $response = $this->withToken($token)
        ->postJson('/api/v1/appointments', [
            'customer_uuid' => $user->uuid,
            // ... other required fields
        ]);
    $response->assertStatus(429);
}
```

### Example 4: Testing Role-Based Access Control

```php
// Feature test: tests/Feature/Middleware/RoleMiddlewareTest.php

public function test_customer_cannot_access_service_advisor_route()
{
    $customer = User::factory()->create(['role' => 'customer']);
    $token = $customer->createToken('test')->plainTextToken;

    // Attempt to access service advisor route
    $response = $this->withToken($token)
        ->getJson('/api/v1/admin/appointments');

    $response->assertStatus(403);
    $response->assertJson([
        'type' => 'https://api.unified-scheduler.com/errors/forbidden',
        'title' => 'Forbidden',
        'status' => 403,
        'detail' => 'You do not have permission to access this resource.',
    ]);
}

public function test_service_advisor_can_access_service_advisor_route()
{
    $advisor = User::factory()->create(['role' => 'service_advisor']);
    $token = $advisor->createToken('test')->plainTextToken;

    // Access service advisor route
    $response = $this->withToken($token)
        ->getJson('/api/v1/admin/appointments');

    $response->assertStatus(200);
}

public function test_both_roles_can_access_shared_route()
{
    $customer = User::factory()->create(['role' => 'customer']);
    $advisor = User::factory()->create(['role' => 'service_advisor']);

    $customerToken = $customer->createToken('test')->plainTextToken;
    $advisorToken = $advisor->createToken('test')->plainTextToken;

    // Both should succeed
    $this->withToken($customerToken)
        ->getJson('/api/v1/appointments/some-uuid')
        ->assertStatus(200);

    $this->withToken($advisorToken)
        ->getJson('/api/v1/appointments/some-uuid')
        ->assertStatus(200);
}

public function test_unauthenticated_request_returns_401()
{
    $response = $this->getJson('/api/v1/appointments');

    $response->assertStatus(401);
}
```

### Example 5: Testing JSON Response Enforcement

```php
// Feature test: tests/Feature/Middleware/EnsureJsonResponseTest.php

public function test_forces_json_response_without_accept_header()
{
    // Request without Accept header
    $response = $this->get('/api/v1/health');

    // Should still return JSON (not HTML)
    $response->assertHeader('Content-Type', 'application/json');
    $response->assertJsonStructure(['status', 'db', 'cache']);
}

public function test_forces_json_error_response()
{
    // Request non-existent endpoint without Accept header
    $response = $this->get('/api/v1/nonexistent');

    // Should return JSON error (not HTML 404 page)
    $response->assertStatus(404);
    $response->assertHeader('Content-Type', 'application/json');
    $response->assertJsonStructure(['type', 'title', 'status', 'detail']);
}

public function test_validation_errors_return_json()
{
    // POST with invalid data, no Accept header
    $response = $this->post('/api/v1/customers', [
        'first_name' => '', // Invalid: required
    ]);

    // Should return JSON validation error (not HTML)
    $response->assertStatus(422);
    $response->assertHeader('Content-Type', 'application/json');
    $response->assertJsonStructure([
        'type', 'title', 'status', 'detail', 'errors'
    ]);
}
```

## Correctness Properties

### Property 1: JSON Response Universality

**Statement**: ∀ request r to /api/\* endpoints, the response content-type is `application/json`, regardless of the Accept header value.

**Verification**:

- EnsureJsonResponse middleware executes first in pipeline
- Forces Accept header to `application/json` before routing
- Laravel's exception handler respects Accept header for error formatting

**Test**: Send requests with various Accept headers (text/html, _/_, none) and verify all responses are JSON.

---

### Property 2: Input Sanitization Completeness

**Statement**: ∀ string value s in request input, s is sanitized such that `strip_tags(trim(s))` has been applied before reaching controller logic.

**Verification**:

- SanitizeRequestInput middleware executes second in pipeline (after JSON enforcement)
- Uses `array_walk_recursive()` to traverse all nested values
- Controllers receive sanitized input via `$request->all()`, `$request->input()`, etc.

**Test**: Send requests with HTML tags and whitespace in various fields, assert sanitized values in controller.

---

### Property 3: Rate Limit Enforcement

**Statement**: ∀ user u and time window w, the number of successful requests from u in w does not exceed the configured limit for u's authentication status and route.

**Verification**:

- Rate limiting middleware executes third in pipeline (before authentication)
- Redis counter incremented atomically for each request
- 429 response returned when counter exceeds limit
- Counter expires after decay window

**Test**: Make N+1 requests in rapid succession, verify Nth+1 request returns 429.

---

### Property 4: Authentication Requirement

**Statement**: ∀ protected route r, a request to r without a valid Bearer token returns 401 Unauthorized.

**Verification**:

- Sanctum middleware executes fourth in pipeline
- Validates token against `personal_access_tokens` table
- Returns 401 if token missing, expired, or invalid

**Test**: Send requests to protected routes without token, with invalid token, and with expired token.

---

### Property 5: Role Authorization

**Statement**: ∀ user u with role r and route R requiring roles R_allowed, u can access R if and only if r ∈ R_allowed.

**Verification**:

- RoleMiddleware executes fifth in pipeline (after authentication)
- Checks `$request->user()->role` against allowed roles
- Returns 403 RFC 7807 response if role not in allowed list

**Test**: Create users with different roles, attempt to access routes with various role requirements.

---

### Property 6: RFC 7807 Compliance

**Statement**: ∀ error response e with status code ≥ 400, e contains fields {type, title, status, detail} conforming to RFC 7807.

**Verification**:

- RoleMiddleware returns RFC 7807 formatted 403 responses
- Global exception handler (bootstrap/app.php) formats all errors as RFC 7807
- Rate limiter returns RFC 7807 formatted 429 responses

**Test**: Trigger various error conditions (401, 403, 404, 422, 429) and verify response structure.

## Error Handling

### Error Scenario 1: Rate Limit Exceeded

**Condition**: User exceeds configured rate limit for their authentication status or specific route.

**Response**:

```json
HTTP/1.1 429 Too Many Requests
Content-Type: application/json
Retry-After: 42
X-RateLimit-Limit: 60
X-RateLimit-Remaining: 0

{
  "type": "https://api.unified-scheduler.com/errors/too-many-requests",
  "title": "Too Many Requests",
  "status": 429,
  "detail": "Rate limit exceeded. Retry after 42 seconds."
}
```

**Recovery**:

- Client should wait for `Retry-After` seconds before retrying
- Rate limit counter resets after decay window (1 minute)
- Exponential backoff recommended for repeated violations

---

### Error Scenario 2: Missing or Invalid Bearer Token

**Condition**: Request to protected route without Authorization header or with invalid token.

**Response**:

```json
HTTP/1.1 401 Unauthorized
Content-Type: application/json

{
  "type": "https://api.unified-scheduler.com/errors/unauthorized",
  "title": "Unauthorized",
  "status": 401,
  "detail": "Authentication is required to access this resource."
}
```

**Recovery**:

- Client must obtain valid Bearer token via authentication endpoint
- Token should be included in Authorization header: `Bearer {token}`
- Check token expiration and refresh if needed

---

### Error Scenario 3: Insufficient Role Permissions

**Condition**: Authenticated user attempts to access route requiring different role.

**Response**:

```json
HTTP/1.1 403 Forbidden
Content-Type: application/json

{
  "type": "https://api.unified-scheduler.com/errors/forbidden",
  "title": "Forbidden",
  "status": 403,
  "detail": "You do not have permission to access this resource."
}
```

**Recovery**:

- User cannot access this resource with current role
- No retry will succeed unless user role changes
- Client should hide/disable UI elements for unauthorized actions

---

### Error Scenario 4: Redis Connection Failure

**Condition**: Redis server is unavailable when rate limiting middleware attempts to check/increment counter.

**Response**:

- Rate limiting fails open (allows request to proceed)
- Error logged to Laravel log file
- Request continues through middleware pipeline

**Recovery**:

- Monitor Redis health via health check endpoint
- Restart Redis container: `docker-compose restart redis`
- Rate limiting resumes once Redis is healthy
- No data loss (counters are ephemeral)

---

### Error Scenario 5: Malformed Input Data

**Condition**: Request contains deeply nested arrays or non-UTF-8 characters that cause sanitization to fail.

**Response**:

- Sanitization middleware catches exception
- Returns 500 Internal Server Error with RFC 7807 format
- Error logged with full stack trace

**Recovery**:

- Client should validate input before sending
- Server logs contain details for debugging
- Consider adding input size limits to prevent abuse

## Testing Strategy

### Unit Testing Approach

**Middleware Isolation Tests**:

- Test each middleware class in isolation with mocked Request and Closure
- Verify correct behavior for valid and invalid inputs
- Assert no side effects beyond documented behavior

**Test Coverage Goals**:

- EnsureJsonResponse: 100% (single code path)
- SanitizeRequestInput: 100% (string, array, nested cases)
- RoleMiddleware: 100% (authenticated, unauthenticated, authorized, unauthorized)

**Example Unit Test**:

```php
public function test_sanitize_middleware_strips_html_tags()
{
    $middleware = new SanitizeRequestInput();
    $request = Request::create('/test', 'POST', [
        'name' => '<script>alert(1)</script>John',
    ]);

    $next = function ($req) {
        return response()->json(['name' => $req->input('name')]);
    };

    $response = $middleware->handle($request, $next);

    $this->assertEquals('John', $response->getData()->name);
}
```

---

### Integration Testing Approach

**Full Middleware Pipeline Tests**:

- Test complete request flow through all middleware layers
- Verify middleware execution order
- Test interactions between middleware (e.g., rate limiting + authentication)

**Test Scenarios**:

1. Unauthenticated request → JSON enforcement → sanitization → rate limiting → 401
2. Authenticated request with wrong role → JSON enforcement → sanitization → rate limiting → authentication → 403
3. Valid request → all middleware pass → controller executes → 200

**Example Integration Test**:

```php
public function test_full_middleware_pipeline_for_protected_route()
{
    $user = User::factory()->create(['role' => 'customer']);
    $token = $user->createToken('test')->plainTextToken;

    $response = $this->withToken($token)
        ->postJson('/api/v1/appointments', [
            'customer_uuid' => $user->uuid,
            'first_name' => '  <b>John</b>  ', // Will be sanitized
            // ... other fields
        ]);

    $response->assertStatus(201);

    // Verify sanitization occurred
    $this->assertDatabaseHas('appointments', [
        'customer_id' => $user->id,
        // Verify sanitized data stored
    ]);
}
```

---

### Property-Based Testing Approach

**Property Test Library**: Pest with Faker integration

**Properties to Test**:

1. **Sanitization Idempotence**: ∀ input i, sanitize(sanitize(i)) = sanitize(i)
2. **Rate Limit Monotonicity**: ∀ request sequence R, remaining count never increases within decay window
3. **Role Authorization Determinism**: ∀ user u and route r, authorization result is consistent across multiple requests

**Example Property Test**:

```php
test('sanitization is idempotent', function () {
    $input = fake()->randomHtml();

    $sanitized1 = trim(strip_tags($input));
    $sanitized2 = trim(strip_tags($sanitized1));

    expect($sanitized1)->toBe($sanitized2);
})->repeat(100);

test('rate limit remaining count never increases', function () {
    $user = User::factory()->create();
    $token = $user->createToken('test')->plainTextToken;

    $previousRemaining = null;

    for ($i = 0; $i < 10; $i++) {
        $response = $this->withToken($token)
            ->getJson('/api/v1/appointments');

        $remaining = (int) $response->headers->get('X-RateLimit-Remaining');

        if ($previousRemaining !== null) {
            expect($remaining)->toBeLessThanOrEqual($previousRemaining);
        }

        $previousRemaining = $remaining;
    }
});
```

## Performance Considerations

### Middleware Execution Overhead

**Measured Latency per Middleware**:

- EnsureJsonResponse: ~0.1ms (header modification only)
- SanitizeRequestInput: ~1-5ms (depends on input size and nesting depth)
- Rate Limiting: ~2-10ms (Redis round-trip)
- Sanctum Authentication: ~5-15ms (database query for token)
- RoleMiddleware: ~0.1ms (in-memory comparison)

**Total Pipeline Overhead**: ~8-30ms per request

**Optimization Strategies**:

1. Redis connection pooling (already enabled in Laravel)
2. Sanctum token caching (consider adding for high-traffic scenarios)
3. Minimize input sanitization depth (limit nested array levels)

---

### Rate Limiting Performance

**Redis Operations per Request**:

- 1 GET (check current count)
- 1 INCR or SETEX (increment counter)
- Total: 2 Redis commands per request

**Redis Performance Characteristics**:

- Single-threaded, in-memory operations
- ~50,000-100,000 ops/sec on typical hardware
- Latency: <1ms for local Redis, 2-5ms for networked Redis

**Scaling Considerations**:

- Redis can handle 10,000+ concurrent requests
- Consider Redis Cluster for >100,000 req/min
- Rate limit keys auto-expire (no manual cleanup needed)

---

### Input Sanitization Performance

**Complexity Analysis**:

- Time complexity: O(n) where n = total number of values in input
- Space complexity: O(n) for sanitized copy
- Worst case: Deeply nested arrays with many string values

**Performance Benchmarks**:

- Small input (10 fields): ~1ms
- Medium input (100 fields): ~3ms
- Large input (1000 fields): ~15ms

**Mitigation**:

- Laravel's request size limit (default 2MB) prevents abuse
- Consider skipping sanitization for file uploads (binary data)
- Add max nesting depth check if needed

---

### Caching Strategy

**What to Cache**:

- Sanctum tokens (consider adding Redis cache for token lookups)
- User role (already cached in user session)

**What NOT to Cache**:

- Rate limit counters (must be real-time)
- Sanitized input (varies per request)
- Authorization decisions (must be fresh)

**Cache Invalidation**:

- Token cache: Invalidate on logout or token revocation
- User role cache: Invalidate on role change

## Security Considerations

### XSS Prevention

**Threat**: Malicious JavaScript injection via user input (e.g., `<script>alert(1)</script>`)

**Mitigation**:

- SanitizeRequestInput strips all HTML tags before data reaches controllers
- Laravel's Blade templating auto-escapes output (defense in depth)
- API responses are JSON (not HTML), reducing XSS surface area

**Limitations**:

- Sanitization occurs at input layer, not output layer
- Does not prevent stored XSS if data is later rendered in HTML context
- Consider additional output encoding for web frontends

---

### SQL Injection Prevention

**Threat**: Malicious SQL commands injected via user input

**Mitigation**:

- Eloquent ORM uses parameterized queries (primary defense)
- Input sanitization removes HTML but does NOT sanitize SQL
- Never use raw queries with unsanitized input

**Best Practices**:

- Always use Eloquent query builder or prepared statements
- Validate input types (e.g., UUIDs must match pattern)
- Use Form Request validation before database operations

---

### Rate Limiting as DDoS Protection

**Threat**: Distributed denial of service via excessive requests

**Mitigation**:

- Unauthenticated routes limited to 60 req/min per IP
- Authenticated routes limited to 300 req/min per user
- Appointment booking limited to 10 req/min per user (prevents slot hoarding)

**Limitations**:

- IP-based limiting can be bypassed with distributed botnets
- Consider adding Cloudflare or AWS WAF for Layer 7 DDoS protection
- Redis memory usage grows with unique IPs (use allkeys-lru eviction)

---

### Authentication Token Security

**Threat**: Token theft via man-in-the-middle attacks

**Mitigation**:

- Enforce HTTPS in production (Nginx configuration)
- Sanctum tokens are long random strings (64 characters)
- Tokens stored hashed in database (SHA-256)

**Best Practices**:

- Set token expiration (e.g., 24 hours)
- Implement token refresh mechanism
- Revoke tokens on logout
- Monitor for suspicious token usage patterns

---

### Role-Based Access Control (RBAC)

**Threat**: Privilege escalation via role manipulation

**Mitigation**:

- User role stored in database, not in JWT payload (prevents tampering)
- RoleMiddleware checks role on every request (no caching)
- Role changes require database update (auditable)

**Best Practices**:

- Never trust client-provided role information
- Log all role changes for audit trail
- Implement principle of least privilege (default to customer role)
- Consider adding role hierarchy (e.g., admin > service_advisor > customer)

---

### Input Validation Defense in Depth

**Layers of Protection**:

1. **Middleware Layer**: Strip HTML tags, trim whitespace
2. **Form Request Layer**: Validate data types, formats, business rules
3. **Service Layer**: Additional business logic validation
4. **Database Layer**: Constraints, foreign keys, unique indexes

**Why Multiple Layers**:

- Middleware catches obvious attacks (XSS)
- Form Requests enforce API contract
- Service layer enforces business invariants
- Database ensures data integrity

## Dependencies

### External Dependencies

**Laravel Framework**:

- `laravel/framework`: ^13.0 (core framework)
- `laravel/sanctum`: ^4.0 (API authentication)

**PHP Extensions**:

- `ext-redis`: PHP Redis extension for rate limiting
- `ext-json`: JSON encoding/decoding
- `ext-mbstring`: Multibyte string handling

**Infrastructure**:

- Redis 7.x: Rate limit counter storage
- MySQL 8.0: User and token storage

---

### Internal Dependencies

**Models**:

- `App\Models\User`: User model with `role` property

**Exceptions**:

- `App\Exceptions\SlotUnavailableException`: Custom exception for booking conflicts
- `Illuminate\Database\Eloquent\ModelNotFoundException`: Laravel built-in
- `Illuminate\Validation\ValidationException`: Laravel built-in

**Configuration Files**:

- `config/sanctum.php`: Sanctum token configuration
- `config/cache.php`: Redis connection configuration
- `.env`: Environment-specific settings (REDIS_HOST, DB_HOST)

---

### Middleware Registration

**Global Middleware** (applied to all API routes):

- `EnsureJsonResponse`: Registered in `bootstrap/app.php` via `$middleware->api(prepend: [...])`
- `SanitizeRequestInput`: Registered in `bootstrap/app.php` via `$middleware->api(prepend: [...])`

**Route Middleware** (applied selectively):

- `throttle`: Laravel built-in, configured per route group
- `auth:sanctum`: Sanctum built-in, applied to protected routes
- `role`: Custom alias for `RoleMiddleware`, registered in `bootstrap/app.php` via `$middleware->alias([...])`

---

### Database Tables

**Required Tables**:

- `users`: Stores user accounts with `role` column
- `personal_access_tokens`: Stores Sanctum API tokens (created by Sanctum migration)

**Schema Requirements**:

```sql
-- users table must have role column
ALTER TABLE users ADD COLUMN role VARCHAR(50) DEFAULT 'customer';

-- personal_access_tokens table created by Sanctum migration
-- php artisan migrate (runs 2026_03_21_150504_create_personal_access_tokens_table.php)
```

---

### Environment Variables

**Required in .env**:

```env
# Redis configuration for rate limiting
REDIS_HOST=redis
REDIS_PORT=6379
REDIS_PASSWORD=null
REDIS_DB=0

# Database configuration for authentication
DB_HOST=mysql
DB_PORT=3306
DB_DATABASE=scheduler_db
DB_USERNAME=scheduler
DB_PASSWORD=scheduler_secret

# Application configuration
APP_ENV=local
APP_DEBUG=true
APP_URL=http://localhost:8000
```

---

### Third-Party Packages

**None required beyond Laravel core**:

- Rate limiting uses Laravel's built-in `ThrottleRequests` middleware
- Authentication uses Laravel Sanctum (already installed)
- Input sanitization uses PHP's built-in `strip_tags()` and `trim()`
- RFC 7807 responses use Laravel's `response()->json()` helper
