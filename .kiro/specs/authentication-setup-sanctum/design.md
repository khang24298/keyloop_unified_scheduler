# Design Document: Authentication Setup (Laravel Sanctum)

## Overview

This design establishes token-based authentication for the Keyloop Unified Service Scheduler using Laravel Sanctum. The system enables secure API access through Bearer tokens, with role-based authorization distinguishing between customers and service advisors. Sanctum provides a lightweight authentication layer that issues personal access tokens stored in the database, validates them on each request, and resolves the authenticated user for protected endpoints. This approach eliminates session-based authentication complexity while maintaining security through token hashing and expiration policies.

## Architecture

```mermaid
graph TB
    Client[API Client] -->|Bearer Token| Nginx[Nginx :8000]
    Nginx -->|FastCGI| Sanctum[Sanctum Middleware]

    subgraph "Authentication Pipeline"
        Sanctum -->|Extract Token| TokenValidator[Token Validator]
        TokenValidator -->|Query| TokenDB[(personal_access_tokens)]
        TokenDB -->|token_id| UserResolver[User Resolver]
        UserResolver -->|Query| UsersDB[(users table)]
        UsersDB -->|User Model| RoleCheck[Role Middleware]
    end

    RoleCheck -->|Authorized| Controller[Protected Controller]
    RoleCheck -.->|403 Forbidden| Client
    TokenValidator -.->|401 Unauthorized| Client

    subgraph "Token Lifecycle"
        Tinker[php artisan tinker] -->|createToken| TokenDB
        Controller -->|$request->user| UserModel[User Model]
    end

    style Sanctum fill:#FFD700
    style TokenValidator fill:#87CEEB
    style RoleCheck fill:#DDA0DD
    style Controller fill:#90EE90
```

## Authentication Flow Sequence

```mermaid
sequenceDiagram
    participant C as Client
    participant N as Nginx
    participant S as Sanctum Middleware
    participant DB as Database
    participant R as RoleMiddleware
    participant Ctrl as Controller

    Note over C: Has Bearer token from Tinker

    C->>N: GET /api/v1/appointments<br/>Authorization: Bearer {token}
    N->>S: Forward request

    S->>S: Extract token from header
    S->>DB: SELECT * FROM personal_access_tokens<br/>WHERE token = SHA256({token})

    alt Token not found or expired
        DB-->>S: No match
        S-->>C: 401 Unauthorized (RFC 7807)
    else Valid token
        DB-->>S: Token record with tokenable_id
        S->>DB: SELECT * FROM users WHERE id = {tokenable_id}
        DB-->>S: User model
        S->>S: Attach user to $request->user()
        S->>R: Continue with authenticated user
    end

    R->>R: Check $request->user()->role

    alt Role not authorized
        R-->>C: 403 Forbidden (RFC 7807)
    else Role authorized
        R->>Ctrl: Execute controller
        Ctrl->>Ctrl: Access $request->user()
        Ctrl-->>C: 200 JSON response
    end
```

## Components and Interfaces

### Component 1: User Model with HasApiTokens Trait

**Purpose**: Represents authenticated users with role-based access control and Sanctum token management capabilities.

**Interface**:

```php
namespace App\Models;

use Laravel\Sanctum\HasApiTokens;
use Illuminate\Foundation\Auth\User as Authenticatable;

interface AuthenticatableUser
{
    /**
     * Create a new personal access token for the user
     *
     * @param string $name Token name for identification
     * @param array $abilities Optional token abilities/scopes
     * @return \Laravel\Sanctum\NewAccessToken
     */
    public function createToken(string $name, array $abilities = ['*']): NewAccessToken;

    /**
     * Get all tokens for the user
     *
     * @return \Illuminate\Database\Eloquent\Relations\MorphMany
     */
    public function tokens(): MorphMany;

    /**
     * Get the user's role
     *
     * @return string 'customer' or 'service_advisor'
     */
    public function getRole(): string;

    /**
     * Check if user has a specific role
     *
     * @param string $role
     * @return bool
     */
    public function hasRole(string $role): bool;
}
```

**Responsibilities**:

- Store user credentials (name, email, password)
- Manage user role (customer or service_advisor)
- Generate personal access tokens via Sanctum
- Provide token relationship for querying user's tokens
- Support UUID-based identification
- Hash passwords automatically via cast

**Execution Order**: Model loaded after Sanctum validates token

**Current Implementation Status**: ⚠️ Needs modification to add `uuid` and `role` columns

---

### Component 2: Sanctum Authentication Middleware

**Purpose**: Validates Bearer tokens and resolves authenticated user for protected routes.

**Interface**:

```php
namespace Laravel\Sanctum\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

interface SanctumAuthenticator
{
    /**
     * Authenticate request using Bearer token
     *
     * @param Request $request
     * @param Closure $next
     * @param string|null $guard Optional guard name
     * @return Response
     */
    public function handle(Request $request, Closure $next, ?string $guard = null): Response;
}
```

**Responsibilities**:

- Extract Bearer token from Authorization header
- Hash token using SHA-256 for database lookup
- Query `personal_access_tokens` table for matching token
- Verify token is not expired (check `expires_at` column)
- Resolve user model via polymorphic `tokenable` relationship
- Attach user to `$request->user()` for downstream access
- Return 401 RFC 7807 response if token invalid/missing/expired

**Execution Order**: Fourth in middleware pipeline (after rate limiting, before role check)

**Token Format**: `Authorization: Bearer {64-character-plaintext-token}`

**Current Implementation Status**: ✅ Already configured via Sanctum package

---

### Component 3: RoleMiddleware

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

**Execution Order**: Fifth in middleware pipeline (after Sanctum authentication)

**Role Values**:

- `customer`: End users booking appointments
- `service_advisor`: Dealership staff managing appointments

**Current Implementation Status**: ✅ Already implemented in `app/Http/Middleware/RoleMiddleware.php`

---

### Component 4: Personal Access Tokens Table

**Purpose**: Stores hashed tokens with metadata for authentication and expiration tracking.

**Interface**:

```php
namespace Laravel\Sanctum;

/**
 * Personal Access Token Model
 */
class PersonalAccessToken extends Model
{
    public int $id;
    public string $tokenable_type; // App\Models\User
    public int $tokenable_id;      // User ID
    public string $name;            // Token name
    public string $token;           // SHA-256 hash (64 chars)
    public ?array $abilities;       // JSON array of scopes
    public ?Carbon $last_used_at;   // Last usage timestamp
    public ?Carbon $expires_at;     // Expiration timestamp
    public Carbon $created_at;
    public Carbon $updated_at;

    /**
     * Get the tokenable model (User)
     */
    public function tokenable(): MorphTo;

    /**
     * Check if token can perform ability
     */
    public function can(string $ability): bool;
}
```

**Validation Rules**:

- `token` must be unique (64-character SHA-256 hash)
- `tokenable_type` must be a valid model class
- `tokenable_id` must reference existing user
- `expires_at` must be null or future timestamp
- `abilities` must be valid JSON array

**Current Implementation Status**: ✅ Migration already exists

## Data Models

### User Model Schema

```php
namespace App\Models;

use Laravel\Sanctum\HasApiTokens;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * Database columns
     */
    public int $id;
    public string $uuid;              // UUID for external identification
    public string $name;              // Full name
    public string $email;             // Unique email
    public ?Carbon $email_verified_at;
    public string $password;          // Hashed password
    public string $role;              // 'customer' or 'service_advisor'
    public ?string $remember_token;
    public Carbon $created_at;
    public Carbon $updated_at;

    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
    ];

    /**
     * The attributes that should be hidden for serialization.
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * Boot method to auto-generate UUID
     */
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($user) {
            if (empty($user->uuid)) {
                $user->uuid = (string) Str::uuid();
            }
        });
    }

    /**
     * Check if user has a specific role
     */
    public function hasRole(string $role): bool
    {
        return $this->role === $role;
    }

    /**
     * Check if user is a customer
     */
    public function isCustomer(): bool
    {
        return $this->role === 'customer';
    }

    /**
     * Check if user is a service advisor
     */
    public function isServiceAdvisor(): bool
    {
        return $this->role === 'service_advisor';
    }
}
```

**Validation Rules**:

- `uuid` must be unique, auto-generated on creation
- `email` must be unique, valid email format
- `password` must be hashed (never stored plaintext)
- `role` must be one of: `customer`, `service_advisor`
- `role` defaults to `customer` if not specified
- `name` required, max 255 characters
- `id` is auto-incrementing primary key (internal use only)

---

### Users Table Migration Schema

```php
Schema::create('users', function (Blueprint $table) {
    $table->id();
    $table->uuid('uuid')->unique();
    $table->string('name');
    $table->string('email')->unique();
    $table->timestamp('email_verified_at')->nullable();
    $table->string('password');
    $table->enum('role', ['customer', 'service_advisor'])->default('customer');
    $table->rememberToken();
    $table->timestamps();

    // Indexes
    $table->index('uuid');
    $table->index('email');
    $table->index('role');
});
```

**Index Strategy**:

- `uuid`: Unique index for external API lookups
- `email`: Unique index for login and duplicate prevention
- `role`: Standard index for role-based queries

---

### Token Generation Response Model

```php
namespace Laravel\Sanctum;

/**
 * New Access Token (returned only once during creation)
 */
class NewAccessToken
{
    public PersonalAccessToken $accessToken; // Database model
    public string $plainTextToken;           // 64-char plaintext (shown once)

    /**
     * Get the token in Bearer format
     */
    public function toArray(): array
    {
        return [
            'token' => $this->plainTextToken,
            'type' => 'Bearer',
            'expires_at' => $this->accessToken->expires_at?->toISOString(),
        ];
    }
}
```

**Security Note**: `plainTextToken` is only available during token creation. The database stores SHA-256 hash, making tokens unrecoverable if lost.

## Algorithmic Pseudocode

### Token Validation Algorithm

```php
/**
 * Sanctum token validation algorithm
 *
 * @param Request $request
 * @return User|null Authenticated user or null
 */
function authenticateRequest(Request $request): ?User
{
    // STEP 1: Extract Bearer token from Authorization header
    $authHeader = $request->header('Authorization');

    if (!$authHeader || !str_starts_with($authHeader, 'Bearer ')) {
        return null; // No token provided
    }

    $plainTextToken = substr($authHeader, 7); // Remove "Bearer " prefix

    // STEP 2: Hash the plaintext token using SHA-256
    $hashedToken = hash('sha256', $plainTextToken);

    // STEP 3: Query personal_access_tokens table
    $tokenRecord = DB::table('personal_access_tokens')
        ->where('token', $hashedToken)
        ->first();

    if (!$tokenRecord) {
        return null; // Token not found
    }

    // STEP 4: Check token expiration
    if ($tokenRecord->expires_at !== null) {
        $expiresAt = Carbon::parse($tokenRecord->expires_at);

        if ($expiresAt->isPast()) {
            return null; // Token expired
        }
    }

    // STEP 5: Update last_used_at timestamp
    DB::table('personal_access_tokens')
        ->where('id', $tokenRecord->id)
        ->update(['last_used_at' => now()]);

    // STEP 6: Resolve user via polymorphic relationship
    $user = User::find($tokenRecord->tokenable_id);

    if (!$user) {
        return null; // User not found (orphaned token)
    }

    // STEP 7: Return authenticated user
    return $user;
}
```

**Preconditions**:

- Request object contains Authorization header (may be missing)
- `personal_access_tokens` table exists and is accessible
- `users` table exists and is accessible
- Token is 64 characters if present

**Postconditions**:

- If valid token: Returns User model, `last_used_at` updated
- If invalid/missing/expired token: Returns null
- No exceptions thrown (graceful failure)
- Database queries use indexed columns (token, id)

**Loop Invariants**: N/A (no loops in this algorithm)

---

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

---

### Token Creation Algorithm (via Tinker)

```php
/**
 * Create a personal access token for a user
 *
 * @param User $user
 * @param string $tokenName
 * @param array $abilities
 * @return NewAccessToken
 */
function createToken(User $user, string $tokenName, array $abilities = ['*']): NewAccessToken
{
    // STEP 1: Generate random 64-character plaintext token
    $plainTextToken = Str::random(64);

    // STEP 2: Hash token using SHA-256
    $hashedToken = hash('sha256', $plainTextToken);

    // STEP 3: Insert token record into database
    $tokenRecord = DB::table('personal_access_tokens')->insertGetId([
        'tokenable_type' => get_class($user),
        'tokenable_id' => $user->id,
        'name' => $tokenName,
        'token' => $hashedToken,
        'abilities' => json_encode($abilities),
        'last_used_at' => null,
        'expires_at' => null, // No expiration by default
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // STEP 4: Return NewAccessToken with plaintext token
    return new NewAccessToken(
        accessToken: PersonalAccessToken::find($tokenRecord),
        plainTextToken: $plainTextToken
    );
}
```

**Preconditions**:

- `$user` is a valid User model instance
- `$tokenName` is a non-empty string
- `$abilities` is an array (may be empty)
- `personal_access_tokens` table exists

**Postconditions**:

- Token record inserted into database with hashed token
- Plaintext token returned (only time it's visible)
- Token is immediately usable for authentication
- No expiration set (token valid indefinitely unless revoked)

**Loop Invariants**: N/A

**Security Note**: Plaintext token must be stored by client immediately. It cannot be retrieved later.

## Key Functions with Formal Specifications

### Function 1: User::createToken()

```php
public function createToken(string $name, array $abilities = ['*']): NewAccessToken
{
    return $this->tokens()->create([
        'name' => $name,
        'token' => hash('sha256', $plainTextToken = Str::random(64)),
        'abilities' => $abilities,
    ]);
}
```

**Preconditions**:

- User model instance exists and is persisted to database
- `$name` is a non-empty string
- `$abilities` is an array (may be empty, defaults to ['*'])
- HasApiTokens trait is used by User model

**Postconditions**:

- New token record created in `personal_access_tokens` table
- Token is hashed using SHA-256 before storage
- Returns NewAccessToken with plaintext token (only time visible)
- Token is immediately valid for authentication
- `created_at` and `updated_at` timestamps set automatically

**Loop Invariants**: N/A

---

### Function 2: Sanctum Middleware::handle()

```php
public function handle(Request $request, Closure $next, ?string $guard = null): Response
{
    if ($token = $request->bearerToken()) {
        $model = Sanctum::$personalAccessTokenModel;
        $accessToken = $model::findToken($token);

        if ($accessToken &&
            $accessToken->can('*') &&
            (!$accessToken->expires_at || $accessToken->expires_at->isFuture())) {

            $request->setUserResolver(fn () => $accessToken->tokenable);
            $accessToken->forceFill(['last_used_at' => now()])->save();

            return $next($request);
        }
    }

    return response()->json([
        'type' => 'https://api.unified-scheduler.com/errors/unauthorized',
        'title' => 'Unauthorized',
        'status' => 401,
        'detail' => 'Authentication is required to access this resource.',
    ], 401);
}
```

**Preconditions**:

- Request may or may not contain Authorization header
- If present, header format is `Bearer {token}`
- `personal_access_tokens` table exists
- `users` table exists

**Postconditions**:

- If valid token: User attached to `$request->user()`, `last_used_at` updated, request proceeds
- If invalid/missing/expired token: 401 RFC 7807 response returned
- No exceptions thrown (graceful failure)
- Response always includes RFC 7807 fields: type, title, status, detail

**Loop Invariants**: N/A

---

### Function 3: RoleMiddleware::handle()

```php
public function handle(Request $request, Closure $next, string ...$roles): Response
{
    $user = $request->user();

    if (!$user || !in_array($user->role, $roles, strict: true)) {
        return response()->json([
            'type' => 'https://api.unified-scheduler.com/errors/forbidden',
            'title' => 'Forbidden',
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

### Function 4: User::hasRole()

```php
public function hasRole(string $role): bool
{
    return $this->role === $role;
}
```

**Preconditions**:

- User model instance exists
- `$role` is a string (may be invalid role name)
- User has `role` attribute set

**Postconditions**:

- Returns true if user's role matches `$role` exactly
- Returns false otherwise
- No side effects
- Case-sensitive comparison

**Loop Invariants**: N/A

## Example Usage

### Example 1: Creating a Token via Tinker

```php
// Open Tinker shell
php artisan tinker

// Create a customer user
$customer = App\Models\User::create([
    'name' => 'John Doe',
    'email' => 'john@example.com',
    'password' => bcrypt('password123'),
    'role' => 'customer',
]);

// Generate a personal access token
$token = $customer->createToken('mobile-app');

// Display the plaintext token (save this - it won't be shown again)
echo $token->plainTextToken;
// Output: 1|a3f5b2c8d9e1f4g7h6i5j4k3l2m1n0o9p8q7r6s5t4u3v2w1x0y9z8a7b6c5d4e3

// Verify token was created
App\Models\User::find($customer->id)->tokens;
// Shows collection with 1 token

// Create a service advisor user
$advisor = App\Models\User::create([
    'name' => 'Jane Smith',
    'email' => 'jane@dealership.com',
    'password' => bcrypt('advisor123'),
    'role' => 'service_advisor',
]);

// Generate token for advisor
$advisorToken = $advisor->createToken('web-dashboard');
echo $advisorToken->plainTextToken;
```

---

### Example 2: Making Authenticated API Requests

```bash
# Without token - should return 401
curl -X GET http://localhost:8000/api/v1/appointments \
  -H "Accept: application/json"

# Response:
# {
#   "type": "https://api.unified-scheduler.com/errors/unauthorized",
#   "title": "Unauthorized",
#   "status": 401,
#   "detail": "Authentication is required to access this resource."
# }

# With valid token - should return 200
curl -X GET http://localhost:8000/api/v1/appointments \
  -H "Accept: application/json" \
  -H "Authorization: Bearer 1|a3f5b2c8d9e1f4g7h6i5j4k3l2m1n0o9p8q7r6s5t4u3v2w1x0y9z8a7b6c5d4e3"

# Response:
# {
#   "data": [
#     {
#       "uuid": "550e8400-e29b-41d4-a716-446655440000",
#       "customer": { ... },
#       "vehicle": { ... },
#       "scheduled_start_at": "2025-06-15T10:00:00Z",
#       "status": "confirmed"
#     }
#   ]
# }

# With expired/invalid token - should return 401
curl -X GET http://localhost:8000/api/v1/appointments \
  -H "Accept: application/json" \
  -H "Authorization: Bearer invalid-token-here"

# Response: 401 Unauthorized
```

---

### Example 3: Route Configuration with Sanctum

```php
// routes/api.php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\V1\AppointmentController;
use App\Http\Controllers\Api\V1\CustomerController;

// Public routes (no authentication required)
Route::get('/health', [HealthController::class, 'check']);

// Protected routes (require valid Bearer token)
Route::middleware(['auth:sanctum'])->group(function () {

    // Customer-only routes
    Route::middleware(['role:customer'])->group(function () {
        Route::get('/customers/{uuid}', [CustomerController::class, 'show']);
        Route::patch('/customers/{uuid}', [CustomerController::class, 'update']);
        Route::post('/appointments', [AppointmentController::class, 'store']);
    });

    // Service advisor-only routes
    Route::middleware(['role:service_advisor'])->group(function () {
        Route::get('/appointments', [AppointmentController::class, 'index']);
        Route::patch('/appointments/{uuid}/cancel', [AppointmentController::class, 'cancel']);
    });

    // Both roles allowed
    Route::middleware(['role:customer,service_advisor'])->group(function () {
        Route::get('/appointments/{uuid}', [AppointmentController::class, 'show']);
    });
});
```

---

### Example 4: Accessing Authenticated User in Controller

```php
namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;

class AppointmentController extends Controller
{
    /**
     * List appointments for authenticated user
     */
    public function index(Request $request)
    {
        // Get authenticated user (resolved by Sanctum)
        $user = $request->user();

        // Customer sees only their appointments
        if ($user->isCustomer()) {
            $appointments = Appointment::where('customer_id', $user->id)
                ->with(['vehicle', 'technician', 'service_bay'])
                ->orderBy('scheduled_start_at', 'desc')
                ->paginate(20);
        }

        // Service advisor sees all appointments
        if ($user->isServiceAdvisor()) {
            $appointments = Appointment::with(['customer', 'vehicle', 'technician', 'service_bay'])
                ->orderBy('scheduled_start_at', 'desc')
                ->paginate(20);
        }

        return AppointmentResource::collection($appointments);
    }

    /**
     * Create appointment (customer only)
     */
    public function store(Request $request)
    {
        $user = $request->user();

        // Validate request
        $validated = $request->validate([
            'vehicle_uuid' => 'required|uuid|exists:vehicles,uuid',
            'service_type_uuid' => 'required|uuid|exists:service_types,uuid',
            'technician_uuid' => 'required|uuid|exists:technicians,uuid',
            'service_bay_uuid' => 'required|uuid|exists:service_bays,uuid',
            'scheduled_start_at' => 'required|date|after:now',
        ]);

        // Ensure vehicle belongs to authenticated customer
        $vehicle = Vehicle::where('uuid', $validated['vehicle_uuid'])
            ->where('customer_id', $user->id)
            ->firstOrFail();

        // Create appointment
        $appointment = AppointmentService::book([
            'customer_id' => $user->id,
            'vehicle_id' => $vehicle->id,
            // ... other fields
        ]);

        return new AppointmentResource($appointment);
    }
}
```

---

### Example 5: Testing Authentication

```php
// tests/Feature/Auth/SanctumAuthenticationTest.php

namespace Tests\Feature\Auth;

use Tests\TestCase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

class SanctumAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_request_returns_401()
    {
        $response = $this->getJson('/api/v1/appointments');

        $response->assertStatus(401);
        $response->assertJson([
            'type' => 'https://api.unified-scheduler.com/errors/unauthorized',
            'title' => 'Unauthorized',
            'status' => 401,
        ]);
    }

    public function test_authenticated_request_with_valid_token_succeeds()
    {
        $user = User::factory()->create(['role' => 'customer']);
        $token = $user->createToken('test-token')->plainTextToken;

        $response = $this->withToken($token)
            ->getJson('/api/v1/appointments');

        $response->assertStatus(200);
    }

    public function test_invalid_token_returns_401()
    {
        $response = $this->withToken('invalid-token-here')
            ->getJson('/api/v1/appointments');

        $response->assertStatus(401);
    }

    public function test_customer_cannot_access_service_advisor_route()
    {
        $customer = User::factory()->create(['role' => 'customer']);
        $token = $customer->createToken('test')->plainTextToken;

        $response = $this->withToken($token)
            ->getJson('/api/v1/admin/appointments');

        $response->assertStatus(403);
        $response->assertJson([
            'type' => 'https://api.unified-scheduler.com/errors/forbidden',
            'status' => 403,
        ]);
    }

    public function test_service_advisor_can_access_service_advisor_route()
    {
        $advisor = User::factory()->create(['role' => 'service_advisor']);
        $token = $advisor->createToken('test')->plainTextToken;

        $response = $this->withToken($token)
            ->getJson('/api/v1/admin/appointments');

        $response->assertStatus(200);
    }

    public function test_user_role_defaults_to_customer()
    {
        $user = User::factory()->create(['role' => null]);

        $this->assertEquals('customer', $user->fresh()->role);
    }
}
```

## Correctness Properties

### Property 1: Token Uniqueness

**Statement**: ∀ tokens t1, t2 ∈ personal_access_tokens, if t1 ≠ t2, then t1.token ≠ t2.token

**Verification**:

- Database enforces UNIQUE constraint on `token` column
- SHA-256 hash collision probability is negligible (2^-256)
- Str::random(64) generates cryptographically secure random tokens

**Test**: Attempt to create two tokens with same plaintext → second insert fails with unique constraint violation

---

### Property 2: Token Irreversibility

**Statement**: ∀ token t stored in database, it is computationally infeasible to derive plaintext token from t.token

**Verification**:

- SHA-256 is a one-way cryptographic hash function
- No reverse lookup possible from hash to plaintext
- Plaintext token only visible during creation (NewAccessToken)

**Test**: Query database for token hash → no method exists to recover plaintext

---

### Property 3: Authentication Idempotence

**Statement**: ∀ request r with valid token t, authenticateRequest(r) returns same User u on every invocation

**Verification**:

- Token hash is deterministic (same plaintext → same hash)
- Database lookup by hash returns same token record
- Polymorphic relationship resolves to same user

**Test**: Make 10 requests with same token → all resolve to same user ID

---

### Property 4: Role Authorization Consistency

**Statement**: ∀ user u with role r, ∀ route R requiring role r', u can access R ⟺ r ∈ r'

**Verification**:

- RoleMiddleware checks `in_array($user->role, $allowedRoles)`
- No caching of authorization decisions (checked on every request)
- Role stored in database, not in token

**Test**: Customer with role='customer' accessing route requiring 'service_advisor' → 403

---

### Property 5: Token Expiration Enforcement

**Statement**: ∀ token t with expires_at = e, if now() > e, then authenticateRequest(r) returns null

**Verification**:

- Sanctum checks `$accessToken->expires_at->isFuture()`
- Expired tokens fail authentication
- No grace period (strict comparison)

**Test**: Create token with `expires_at` in past → authentication fails with 401

---

### Property 6: User-Token Relationship Integrity

**Statement**: ∀ token t, t.tokenable_id references existing user u ∈ users

**Verification**:

- Foreign key constraint on `tokenable_id` (if configured)
- Sanctum checks `$accessToken->tokenable` exists before returning user
- Orphaned tokens (user deleted) fail authentication gracefully

**Test**: Delete user, attempt to use their token → 401 (no exception thrown)

---

### Property 7: Last Used Timestamp Accuracy

**Statement**: ∀ successful authentication with token t, t.last_used_at is updated to current timestamp

**Verification**:

- Sanctum updates `last_used_at` on every successful authentication
- Timestamp reflects actual usage, not creation time
- Useful for token auditing and cleanup

**Test**: Authenticate with token, query database → `last_used_at` matches request time (±1 second)

---

## Error Handling

### Error Scenario 1: Missing Authorization Header

**Condition**: Request does not include `Authorization` header

**Response**:

- Sanctum middleware returns 401 RFC 7807 response
- No database queries executed
- Fast failure path

**Recovery**:

- Client must include `Authorization: Bearer {token}` header
- Obtain token via Tinker or future login endpoint

**RFC 7807 Response**:

```json
{
    "type": "https://api.unified-scheduler.com/errors/unauthorized",
    "title": "Unauthorized",
    "status": 401,
    "detail": "Authentication is required to access this resource."
}
```

---

### Error Scenario 2: Invalid Token Format

**Condition**: Authorization header present but token is malformed (not 64 characters, wrong format)

**Response**:

- Sanctum attempts to hash token
- Database lookup returns no match
- Returns 401 RFC 7807 response

**Recovery**:

- Verify token was copied correctly (no truncation, no extra spaces)
- Regenerate token if lost or corrupted

---

### Error Scenario 3: Expired Token

**Condition**: Token exists in database but `expires_at` is in the past

**Response**:

- Sanctum checks `$accessToken->expires_at->isFuture()`
- Returns 401 RFC 7807 response
- Token remains in database (not deleted)

**Recovery**:

- Generate new token via Tinker
- Implement token refresh endpoint (future enhancement)
- Delete expired token: `$user->tokens()->where('id', $tokenId)->delete()`

---

### Error Scenario 4: Role Mismatch

**Condition**: Valid token, authenticated user, but user's role not in allowed roles for route

**Response**:

- RoleMiddleware returns 403 RFC 7807 response
- User is authenticated but not authorized

**Recovery**:

- Verify user has correct role in database
- Update user role if needed: `$user->update(['role' => 'service_advisor'])`
- Use correct endpoint for user's role

**RFC 7807 Response**:

```json
{
    "type": "https://api.unified-scheduler.com/errors/forbidden",
    "title": "Forbidden",
    "status": 403,
    "detail": "You do not have permission to access this resource."
}
```

---

### Error Scenario 5: Orphaned Token (User Deleted)

**Condition**: Token exists but `tokenable_id` references deleted user

**Response**:

- Sanctum queries user: `User::find($tokenRecord->tokenable_id)`
- Returns null
- Returns 401 RFC 7807 response (not 500)

**Recovery**:

- Token is effectively invalid
- User must re-register and obtain new token
- Cleanup orphaned tokens: `PersonalAccessToken::whereDoesntHave('tokenable')->delete()`

---

### Error Scenario 6: Database Connection Failure

**Condition**: MySQL is unreachable when Sanctum tries to validate token

**Response**:

- PDOException thrown
- Global exception handler catches it
- Returns 503 Service Unavailable RFC 7807 response

**Recovery**:

- Check MySQL container health: `docker-compose ps`
- Restart MySQL: `docker-compose restart mysql`
- Verify database credentials in .env

---

## Testing Strategy

### Unit Testing Approach

**User Model Tests**:

- Verify `uuid` auto-generation on creation
- Verify `role` defaults to 'customer'
- Verify `hasRole()` method returns correct boolean
- Verify `isCustomer()` and `isServiceAdvisor()` helpers
- Verify `createToken()` returns NewAccessToken with plaintext

**Test Method**: PHPUnit tests in `tests/Unit/Models/UserTest.php`

---

### Feature Testing Approach

**Authentication Flow Tests**:

- Unauthenticated request → 401
- Valid token → 200 (or appropriate status)
- Invalid token → 401
- Expired token → 401
- Customer accessing customer route → 200
- Customer accessing service advisor route → 403
- Service advisor accessing service advisor route → 200

**Test Method**: Feature tests in `tests/Feature/Auth/SanctumAuthenticationTest.php`

---

### Integration Testing Approach

**End-to-End Authentication**:

- Create user via factory
- Generate token via `createToken()`
- Make HTTP request with token
- Verify `$request->user()` resolves correctly in controller
- Verify role-based access control works across multiple routes

**Test Method**: Feature tests with database transactions

---

### Database Testing Approach

**Migration Tests**:

- Verify `users` table has `uuid`, `role` columns
- Verify `role` column has ENUM constraint with correct values
- Verify `role` defaults to 'customer'
- Verify `uuid` has unique constraint
- Verify indexes exist on `uuid`, `email`, `role`

**Test Method**: Migration tests in `tests/Feature/Database/UsersMigrationTest.php`

---

## Performance Considerations

**Token Validation Performance**:

- Database lookup by indexed `token` column (SHA-256 hash)
- Single query to `personal_access_tokens` table
- Single query to `users` table (by primary key)
- Total: 2 queries per authenticated request
- Expected latency: <10ms

**Optimization Strategies**:

- Index on `personal_access_tokens.token` (unique, already exists)
- Index on `users.id` (primary key, already exists)
- Consider Redis caching for frequently used tokens (future enhancement)

**Token Storage Size**:

- Each token: ~200 bytes (64-char hash + metadata)
- 10,000 tokens: ~2 MB
- Negligible storage impact

**Cleanup Strategy**:

- Periodically delete expired tokens: `PersonalAccessToken::where('expires_at', '<', now())->delete()`
- Delete unused tokens: `PersonalAccessToken::where('last_used_at', '<', now()->subMonths(6))->delete()`
- Run via scheduled task (future enhancement)

---

## Security Considerations

**Token Storage**:

- Tokens hashed with SHA-256 before database storage
- Plaintext token only visible during creation
- No way to recover plaintext from database

**Token Transmission**:

- Tokens transmitted via HTTPS only (enforce in production)
- Authorization header (not URL parameter to avoid logging)
- Bearer token format (standard OAuth 2.0 convention)

**Token Lifetime**:

- No expiration by default (tokens valid indefinitely)
- Consider setting `expires_at` for production (e.g., 30 days)
- Implement token refresh mechanism (future enhancement)

**Role-Based Access Control**:

- Role stored in database, not in token
- Role changes take effect immediately (no token reissue needed)
- Strict role checking with `in_array(..., strict: true)`

**Brute Force Protection**:

- Rate limiting applied before authentication (60 req/min per IP)
- Failed authentication attempts do not reveal whether user exists
- No account lockout (stateless tokens)

**Token Revocation**:

- Delete token from database: `$user->tokens()->where('id', $tokenId)->delete()`
- Immediate effect (next request with that token fails)
- Revoke all user tokens: `$user->tokens()->delete()`

---

## Dependencies

**Laravel Packages**:

- `laravel/sanctum` (^4.0) - Token authentication
- `illuminate/database` (^13.0) - Database ORM
- `illuminate/support` (^13.0) - Helper functions

**Database Tables**:

- `users` - User accounts with roles
- `personal_access_tokens` - Sanctum tokens

**Middleware**:

- `auth:sanctum` - Sanctum authentication middleware (built-in)
- `role:{roles}` - Custom role authorization middleware (already implemented)

**Configuration Files**:

- `config/auth.php` - Authentication guards and providers
- `config/sanctum.php` - Sanctum configuration
- `.env` - Environment variables

**PHP Extensions**:

- `hash` - SHA-256 hashing (built-in)
- `random` - Cryptographically secure random token generation (built-in)
