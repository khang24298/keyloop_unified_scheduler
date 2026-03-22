# Design Document: Global Exception Handling (RFC 7807)

## Overview

This design establishes a centralized exception handling system for the Keyloop Unified Service Scheduler API that transforms all errors into RFC 7807 Problem Details format. The system intercepts Laravel exceptions at the application boundary, maps them to appropriate HTTP status codes, and renders consistent JSON responses with type URIs, human-readable titles, and detailed error messages. This approach eliminates inconsistent error formats across endpoints, prevents stack trace leakage in production, and provides API consumers with parseable, machine-readable error structures without requiring documentation lookups.

## Architecture

```mermaid
graph TB
    Request[HTTP Request] --> Middleware[Middleware Pipeline]
    Middleware --> Controller[Controller Logic]

    Controller -->|Success| Response[JSON Response]
    Controller -->|Exception| Handler[Exception Handler]

    Handler --> Detector{Exception Type?}

    Detector -->|ModelNotFoundException| E404[404 Handler]
    Detector -->|ValidationException| E422[422 Handler]
    Detector -->|SlotUnavailableException| E409[409 Handler]
    Detector -->|HttpException| EHttp[HTTP Handler]
    Detector -->|Other| E500[500 Handler]

    E404 --> RFC7807[RFC 7807 Transformer]
    E422 --> RFC7807
    E409 --> RFC7807
    EHttp --> RFC7807
    E500 --> RFC7807

    RFC7807 -->|APP_DEBUG=false| Sanitize[Strip Stack Traces]
    RFC7807 -->|APP_DEBUG=true| Debug[Include Debug Info]

    Sanitize --> JSONResponse[JSON Response]
    Debug --> JSONResponse

    JSONResponse --> Client[API Consumer]

    style Handler fill:#FFB6C1
    style RFC7807 fill:#90EE90
    style Sanitize fill:#FFD700
```

````

## Main Algorithm/Workflow

```mermaid
sequenceDiagram
    participant Client
    participant Middleware
    participant Controller
    participant Handler as Exception Handler
    participant Transformer as RFC 7807 Transformer
    participant Logger

    Client->>Middleware: POST /api/v1/appointments
    Middleware->>Controller: Forward request

    Controller->>Controller: Validate input

    alt Validation Fails
        Controller->>Handler: throw ValidationException
        Handler->>Transformer: transform(ValidationException)
        Transformer->>Transformer: Build RFC 7807 structure
        Transformer-->>Client: 422 with errors map
    else Slot Conflict
        Controller->>Handler: throw SlotUnavailableException
        Handler->>Logger: Log conflict details
        Handler->>Transformer: transform(SlotUnavailableException)
        Transformer-->>Client: 409 RFC 7807
    else Resource Not Found
        Controller->>Handler: throw ModelNotFoundException
        Handler->>Transformer: transform(ModelNotFoundException)
        Transformer-->>Client: 404 RFC 7807
    else Success
        Controller-->>Client: 201 Created
    end

    Note over Transformer,Client: All responses follow RFC 7807<br/>No stack traces in production
````

## Components and Interfaces

### Component 1: RFC 7807 Problem Details Transformer

**Purpose**: Converts Laravel exceptions into standardized RFC 7807 Problem Details JSON responses.

**Interface**:

```php
namespace App\Http\Responses;

interface ProblemDetailsTransformer
{
    /**
     * Transform exception to RFC 7807 response
     *
     * @param \Throwable $exception
     * @param bool $debug Whether to include debug information
     * @return array RFC 7807 structure
     */
    public function transform(\Throwable $exception, bool $debug = false): array;

    /**
     * Get HTTP status code for exception
     *
     * @param \Throwable $exception
     * @return int HTTP status code
     */
    public function getStatusCode(\Throwable $exception): int;

    /**
     * Get type URI for exception
     *
     * @param \Throwable $exception
     * @return string Type URI
     */
    public function getTypeUri(\Throwable $exception): string;
}
```

**Responsibilities**:

- Map exception types to HTTP status codes
- Generate type URIs following RFC 7807 format
- Extract human-readable titles and details
- Include validation errors map for 422 responses
- Strip stack traces when APP_DEBUG=false
- Add debug information when APP_DEBUG=true

**Execution Order**: Invoked by Laravel's exception handler after exception is caught

---

### Component 2: Custom Exception Classes

**Purpose**: Domain-specific exceptions that map to specific HTTP status codes and RFC 7807 responses.

**Interface**:

```php
namespace App\Exceptions;

interface DomainException
{
    /**
     * Get HTTP status code for this exception
     *
     * @return int
     */
    public function getStatusCode(): int;

    /**
     * Get RFC 7807 type URI
     *
     * @return string
     */
    public function getTypeUri(): string;

    /**
     * Get human-readable title
     *
     * @return string
     */
    public function getTitle(): string;
}
```

**Custom Exception Classes**:

- `SlotUnavailableException` → 409 Conflict
- `AppointmentConflictException` → 409 Conflict
- `UnauthorizedException` → 401 Unauthorized
- `ForbiddenException` → 403 Forbidden
- `ResourceNotFoundException` → 404 Not Found

**Responsibilities**:

- Provide domain-specific error messages
- Define HTTP status codes
- Define RFC 7807 type URIs
- Support additional context data

---

### Component 3: Global Exception Handler

**Purpose**: Centralized exception handling that intercepts all exceptions and delegates to RFC 7807 transformer.

**Interface**:

```php
namespace App\Exceptions;

use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;

interface GlobalExceptionHandler
{
    /**
     * Register exception rendering callbacks
     *
     * @return void
     */
    public function register(): void;

    /**
     * Render exception as HTTP response
     *
     * @param \Illuminate\Http\Request $request
     * @param \Throwable $exception
     * @return \Illuminate\Http\Response
     */
    public function render($request, \Throwable $exception);
}
```

**Responsibilities**:

- Catch all unhandled exceptions
- Delegate to RFC 7807 transformer
- Log exceptions appropriately
- Prevent stack trace leakage in production
- Return JSON responses for API routes

**Execution Order**: Last line of defense before response is sent to client

---

## Data Models

### RFC 7807 Problem Details Structure

```php
namespace App\Http\Responses;

/**
 * RFC 7807 Problem Details for HTTP APIs
 * @see https://tools.ietf.org/html/rfc7807
 */
class ProblemDetails
{
    /**
     * URI reference identifying the problem type
     * @var string
     */
    public string $type;

    /**
     * Short, human-readable summary
     * @var string
     */
    public string $title;

    /**
     * HTTP status code
     * @var int
     */
    public int $status;

    /**
     * Human-readable explanation specific to this occurrence
     * @var string
     */
    public string $detail;

    /**
     * Optional: Field-level validation errors (422 only)
     * @var array|null
     */
    public ?array $errors = null;

    /**
     * Optional: URI reference to the specific occurrence
     * @var string|null
     */
    public ?string $instance = null;

    /**
     * Convert to array for JSON response
     *
     * @return array
     */
    public function toArray(): array
    {
        $response = [
            'type' => $this->type,
            'title' => $this->title,
            'status' => $this->status,
            'detail' => $this->detail,
        ];

        if ($this->errors !== null) {
            $response['errors'] = $this->errors;
        }

        if ($this->instance !== null) {
            $response['instance'] = $this->instance;
        }

        return $response;
    }
}
```

**Validation Rules**:

- `type` must be a valid URI (HTTPS preferred)
- `title` should be generic and reusable across occurrences
- `status` must match HTTP response status code
- `detail` should be specific to this occurrence
- `errors` only included for validation failures (422)
- `instance` is optional, can reference request ID or resource URI

---

### Exception to Status Code Mapping

```php
namespace App\Exceptions;

class ExceptionStatusMap
{
    /**
     * Map exception classes to HTTP status codes
     */
    public const STATUS_MAP = [
        \Illuminate\Database\Eloquent\ModelNotFoundException::class => 404,
        \Illuminate\Validation\ValidationException::class => 422,
        \App\Exceptions\SlotUnavailableException::class => 409,
        \App\Exceptions\AppointmentConflictException::class => 409,
        \Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException::class => 401,
        \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException::class => 403,
        \Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class => 404,
        \Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException::class => 405,
        \Symfony\Component\HttpKernel\Exception\HttpException::class => 'dynamic', // Uses exception's status code
    ];

    /**
     * Map exception classes to RFC 7807 type URIs
     */
    public const TYPE_URI_MAP = [
        \Illuminate\Database\Eloquent\ModelNotFoundException::class => 'https://api.unified-scheduler.com/errors/not-found',
        \Illuminate\Validation\ValidationException::class => 'https://api.unified-scheduler.com/errors/validation',
        \App\Exceptions\SlotUnavailableException::class => 'https://api.unified-scheduler.com/errors/slot-unavailable',
        \App\Exceptions\AppointmentConflictException::class => 'https://api.unified-scheduler.com/errors/appointment-conflict',
        \Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException::class => 'https://api.unified-scheduler.com/errors/unauthorized',
        \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException::class => 'https://api.unified-scheduler.com/errors/forbidden',
        \Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class => 'https://api.unified-scheduler.com/errors/not-found',
        \Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException::class => 'https://api.unified-scheduler.com/errors/method-not-allowed',
    ];

    /**
     * Map exception classes to human-readable titles
     */
    public const TITLE_MAP = [
        \Illuminate\Database\Eloquent\ModelNotFoundException::class => 'Not Found',
        \Illuminate\Validation\ValidationException::class => 'Validation Error',
        \App\Exceptions\SlotUnavailableException::class => 'Slot Unavailable',
        \App\Exceptions\AppointmentConflictException::class => 'Appointment Conflict',
        \Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException::class => 'Unauthorized',
        \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException::class => 'Forbidden',
        \Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class => 'Not Found',
        \Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException::class => 'Method Not Allowed',
    ];
}
```

---

## Algorithmic Pseudocode

### Exception Transformation Algorithm

```php
/**
 * Transform exception to RFC 7807 Problem Details
 *
 * @param Throwable $exception
 * @param bool $debug
 * @return array RFC 7807 structure
 */
function transformException(Throwable $exception, bool $debug): array
{
    // STEP 1: Determine HTTP status code
    $statusCode = getStatusCode($exception);

    // STEP 2: Get type URI
    $typeUri = getTypeUri($exception);

    // STEP 3: Get human-readable title
    $title = getTitle($exception);

    // STEP 4: Get detailed message
    $detail = $exception->getMessage() ?: getDefaultDetail($statusCode);

    // STEP 5: Build base RFC 7807 structure
    $response = [
        'type' => $typeUri,
        'title' => $title,
        'status' => $statusCode,
        'detail' => $detail,
    ];

    // STEP 6: Add validation errors if ValidationException
    if ($exception instanceof ValidationException) {
        $response['errors'] = $exception->errors();
    }

    // STEP 7: Add debug information if APP_DEBUG=true
    if ($debug) {
        $response['debug'] = [
            'exception' => get_class($exception),
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
            'trace' => $exception->getTraceAsString(),
        ];
    }

    // STEP 8: Return RFC 7807 structure
    return $response;
}
```

**Preconditions**:

- `$exception` is a valid Throwable instance
- `$debug` is a boolean value (typically from config('app.debug'))

**Postconditions**:

- Returns array with required RFC 7807 fields: type, title, status, detail
- If ValidationException: includes errors map
- If debug mode: includes exception class, file, line, trace
- If production mode: no stack traces or sensitive information

**Loop Invariants**: N/A (no loops in this algorithm)

---

### Status Code Resolution Algorithm

```php
/**
 * Resolve HTTP status code from exception
 *
 * @param Throwable $exception
 * @return int HTTP status code
 */
function getStatusCode(Throwable $exception): int
{
    // STEP 1: Check if exception is HttpException (has getStatusCode method)
    if ($exception instanceof HttpException) {
        return $exception->getStatusCode();
    }

    // STEP 2: Check exception class mapping
    $exceptionClass = get_class($exception);

    if (isset(ExceptionStatusMap::STATUS_MAP[$exceptionClass])) {
        $mappedStatus = ExceptionStatusMap::STATUS_MAP[$exceptionClass];

        // If mapped to 'dynamic', use exception's status code
        if ($mappedStatus === 'dynamic' && method_exists($exception, 'getStatusCode')) {
            return $exception->getStatusCode();
        }

        return $mappedStatus;
    }

    // STEP 3: Default to 500 Internal Server Error
    return 500;
}
```

**Preconditions**:

- `$exception` is a valid Throwable instance

**Postconditions**:

- Returns integer between 400-599 (HTTP error status codes)
- HttpException instances return their own status code
- Mapped exceptions return configured status code
- Unknown exceptions default to 500

**Loop Invariants**: N/A

---

### Type URI Generation Algorithm

```php
/**
 * Generate RFC 7807 type URI for exception
 *
 * @param Throwable $exception
 * @return string Type URI
 */
function getTypeUri(Throwable $exception): string
{
    // STEP 1: Check if exception implements DomainException interface
    if ($exception instanceof DomainException) {
        return $exception->getTypeUri();
    }

    // STEP 2: Check exception class mapping
    $exceptionClass = get_class($exception);

    if (isset(ExceptionStatusMap::TYPE_URI_MAP[$exceptionClass])) {
        return ExceptionStatusMap::TYPE_URI_MAP[$exceptionClass];
    }

    // STEP 3: Generate generic type URI based on status code
    $statusCode = getStatusCode($exception);

    return "https://api.unified-scheduler.com/errors/http-{$statusCode}";
}
```

**Preconditions**:

- `$exception` is a valid Throwable instance

**Postconditions**:

- Returns valid HTTPS URI
- DomainException instances return custom type URI
- Mapped exceptions return configured type URI
- Unknown exceptions return generic URI with status code

**Loop Invariants**: N/A

---

## Key Functions with Formal Specifications

### Function 1: ProblemDetails::create()

```php
public static function create(
    string $type,
    string $title,
    int $status,
    string $detail,
    ?array $errors = null
): array
```

**Preconditions**:

- `$type` is a valid URI string
- `$title` is a non-empty string
- `$status` is an integer between 400-599
- `$detail` is a non-empty string
- `$errors` is null or an associative array

**Postconditions**:

- Returns array with keys: type, title, status, detail
- If `$errors` is not null, array includes errors key
- Array structure conforms to RFC 7807 specification
- No sensitive information included

**Loop Invariants**: N/A

---

### Function 2: ExceptionHandler::render()

```php
public function render($request, Throwable $exception)
```

**Preconditions**:

- `$request` is a valid Illuminate\Http\Request instance
- `$exception` is a Throwable instance

**Postconditions**:

- Returns Illuminate\Http\Response with JSON content
- Response status code matches exception status code
- Response body conforms to RFC 7807 format
- If APP_DEBUG=false, no stack traces included
- If APP_DEBUG=true, debug information included

**Loop Invariants**: N/A

---

### Function 3: SlotUnavailableException::\_\_construct()

```php
public function __construct(
    string $message = 'The requested time slot is no longer available.',
    int $code = 0,
    ?Throwable $previous = null
)
```

**Preconditions**:

- `$message` is a string (may be empty, defaults to standard message)
- `$code` is an integer (typically 0 for application exceptions)
- `$previous` is null or a Throwable instance

**Postconditions**:

- Exception instance created with message
- Exception can be caught and transformed to RFC 7807
- Exception maps to 409 Conflict status code
- Exception has type URI: https://api.unified-scheduler.com/errors/slot-unavailable

**Loop Invariants**: N/A

---

## Example Usage

### Example 1: ModelNotFoundException → 404 RFC 7807

```php
// Controller code
public function show(string $uuid)
{
    // If appointment not found, Laravel throws ModelNotFoundException
    $appointment = Appointment::where('uuid', $uuid)->firstOrFail();

    return new AppointmentResource($appointment);
}

// Request
GET /api/v1/appointments/invalid-uuid-12345

// Response (404)
{
    "type": "https://api.unified-scheduler.com/errors/not-found",
    "title": "Not Found",
    "status": 404,
    "detail": "The requested resource was not found."
}
```

---

### Example 2: ValidationException → 422 with Errors Map

```php
// Form Request validation
public function rules(): array
{
    return [
        'customer_uuid' => 'required|uuid|exists:customers,uuid',
        'vehicle_uuid' => 'required|uuid|exists:vehicles,uuid',
        'scheduled_start_at' => 'required|date|after:now',
    ];
}

// Request
POST /api/v1/appointments
{
    "customer_uuid": "invalid",
    "scheduled_start_at": "2025-01-01"
}

// Response (422)
{
    "type": "https://api.unified-scheduler.com/errors/validation",
    "title": "Validation Error",
    "status": 422,
    "detail": "The given data was invalid.",
    "errors": {
        "customer_uuid": [
            "The customer uuid field must be a valid UUID.",
            "The selected customer uuid is invalid."
        ],
        "vehicle_uuid": [
            "The vehicle uuid field is required."
        ],
        "scheduled_start_at": [
            "The scheduled start at field must be a date after now."
        ]
    }
}
```

---

### Example 3: SlotUnavailableException → 409 RFC 7807

```php
// Service code
public function book(array $data): Appointment
{
    DB::transaction(function () use ($data) {
        // Lock resources for update
        $bay = ServiceBay::where('uuid', $data['service_bay_uuid'])
            ->lockForUpdate()
            ->first();

        // Check availability
        if (!$this->isBayFree($bay, $data['scheduled_start_at'], $data['scheduled_end_at'])) {
            throw new SlotUnavailableException(
                'The selected service bay is no longer available for the requested time.'
            );
        }

        // Create appointment
        return Appointment::create($data);
    });
}

// Request
POST /api/v1/appointments
{
    "service_bay_uuid": "abc-123",
    "scheduled_start_at": "2025-06-15T10:00:00Z",
    "scheduled_end_at": "2025-06-15T11:00:00Z"
}

// Response (409)
{
    "type": "https://api.unified-scheduler.com/errors/slot-unavailable",
    "title": "Slot Unavailable",
    "status": 409,
    "detail": "The selected service bay is no longer available for the requested time."
}
```

---

### Example 4: HttpException (403) → RFC 7807

```php
// Middleware code
public function handle(Request $request, Closure $next, string ...$roles): Response
{
    $user = $request->user();

    if (!$user || !in_array($user->role, $roles)) {
        throw new AccessDeniedHttpException(
            'You do not have permission to access this resource.'
        );
    }

    return $next($request);
}

// Request (customer trying to access service advisor route)
GET /api/v1/admin/appointments
Authorization: Bearer {customer-token}

// Response (403)
{
    "type": "https://api.unified-scheduler.com/errors/forbidden",
    "title": "Forbidden",
    "status": 403,
    "detail": "You do not have permission to access this resource."
}
```

---

### Example 5: Production vs Debug Mode

```php
// Same exception in different environments

// APP_DEBUG=false (Production)
{
    "type": "https://api.unified-scheduler.com/errors/slot-unavailable",
    "title": "Slot Unavailable",
    "status": 409,
    "detail": "The selected service bay is no longer available."
}

// APP_DEBUG=true (Development)
{
    "type": "https://api.unified-scheduler.com/errors/slot-unavailable",
    "title": "Slot Unavailable",
    "status": 409,
    "detail": "The selected service bay is no longer available.",
    "debug": {
        "exception": "App\\Exceptions\\SlotUnavailableException",
        "file": "/var/www/html/app/Services/Domain/Scheduling/AppointmentService.php",
        "line": 142,
        "trace": "#0 /var/www/html/app/Http/Controllers/Api/V1/AppointmentController.php(45): App\\Services\\Domain\\Scheduling\\AppointmentService->book()\n#1 ..."
    }
}
```

---

## Correctness Properties

### Property 1: All Exceptions Return RFC 7807 Format

**Statement**: ∀ exception e thrown in API routes, the response r contains fields {type, title, status, detail} conforming to RFC 7807.

**Verification**:

- Every exception caught by global handler is transformed
- Response always includes required RFC 7807 fields
- Response Content-Type is application/json

**Test**: Throw various exceptions, assert response structure matches RFC 7807 schema.

---

### Property 2: No Stack Traces in Production

**Statement**: ∀ exception e, if APP_DEBUG=false, then response r does NOT contain fields {exception, file, line, trace}.

**Verification**:

- Production responses exclude debug information
- Stack traces never exposed to clients
- Only safe error messages returned

**Test**: Set APP_DEBUG=false, throw exception, assert response has no debug keys.

---

### Property 3: Status Code Consistency

**Statement**: ∀ exception e with mapped status code s, the HTTP response status equals s AND response.status field equals s.

**Verification**:

- HTTP status code matches RFC 7807 status field
- Exception mapping is consistent
- No mismatches between header and body

**Test**: For each exception type, assert HTTP status === response.status.

---

### Property 4: Validation Errors Include Field Map

**Statement**: ∀ ValidationException e, response r includes errors field with map of field names to error messages.

**Verification**:

- 422 responses always include errors map
- Field names match request input keys
- Error messages are human-readable

**Test**: Submit invalid data, assert response.errors contains field-level errors.

---

### Property 5: Type URIs Are Valid HTTPS URIs

**Statement**: ∀ response r with RFC 7807 format, r.type is a valid HTTPS URI.

**Verification**:

- All type URIs start with https://
- URIs follow consistent pattern: https://api.unified-scheduler.com/errors/{error-type}
- URIs are unique per error type

**Test**: For each exception type, assert type URI matches pattern and is valid.

---

## Error Handling

### Error Scenario 1: Unknown Exception Type

**Condition**: An exception is thrown that is not in the exception mapping.

**Response**:

- Default to 500 Internal Server Error
- Use generic type URI: https://api.unified-scheduler.com/errors/http-500
- Title: "Internal Server Error"
- Detail: Generic message (no exception details in production)

**Recovery**:

- Log full exception details for debugging
- Return safe error message to client
- Add exception to mapping if it should have specific handling

---

### Error Scenario 2: Exception During Exception Handling

**Condition**: An error occurs while transforming an exception to RFC 7807.

**Response**:

- Laravel's fallback exception handler takes over
- Returns minimal JSON response
- Logs critical error

**Recovery**:

- Fix bug in exception handler
- Ensure transformer is robust
- Add unit tests for edge cases

---

### Error Scenario 3: Non-JSON Request to API Route

**Condition**: Client sends request without Accept: application/json header.

**Response**:

- EnsureJsonResponse middleware forces JSON
- Exception handler returns RFC 7807 JSON (not HTML)
- Client receives JSON error even without proper Accept header

**Recovery**: No recovery needed, middleware handles this automatically.

---

## Testing Strategy

### Unit Testing Approach

**Exception Transformation**:

- Test each exception type maps to correct status code
- Test type URI generation for each exception
- Test title generation for each exception
- Test detail extraction from exception message
- Test validation errors inclusion for ValidationException
- Test debug information inclusion when APP_DEBUG=true
- Test debug information exclusion when APP_DEBUG=false

**Test Method**: Unit tests for ProblemDetails transformer with mocked exceptions.

---

### Integration Testing Approach

**End-to-End Exception Handling**:

- Test ModelNotFoundException from controller
- Test ValidationException from form request
- Test SlotUnavailableException from service
- Test HttpException from middleware
- Test response structure matches RFC 7807 schema
- Test HTTP status code matches response.status field

**Test Method**: Feature tests that trigger real exceptions through HTTP requests.

---

### Property-Based Testing Approach

**Property Test Library**: PHPUnit with custom property generators

**Properties to Test**:

1. All exceptions return valid RFC 7807 structure
2. Status codes are always in 400-599 range
3. Type URIs always start with https://
4. Debug information only present when APP_DEBUG=true
5. Validation errors always present for 422 responses

**Test Method**: Generate random exceptions, assert properties hold for all cases.

---

## Performance Considerations

**Exception Transformation Overhead**:

- Transformation adds ~1-2ms per exception
- Negligible compared to typical request processing time
- No database queries during transformation

**Logging Performance**:

- Exceptions logged asynchronously when possible
- Log level configurable (error, warning, info)
- Production logs exclude verbose stack traces

**Caching**:

- Exception mappings are static (no runtime lookups)
- Type URIs are constants (no string concatenation)
- Transformer is stateless (no memory overhead)

---

## Security Considerations

**Information Disclosure**:

- Stack traces never exposed in production (APP_DEBUG=false)
- Exception class names not exposed in production
- File paths not exposed in production
- Only safe error messages returned to clients

**Error Message Sanitization**:

- User input not directly included in error messages
- Database constraint errors sanitized
- Internal system details hidden

**Logging Security**:

- Sensitive data (passwords, tokens) not logged
- Exception logs stored securely
- Log access restricted to authorized personnel

---

## Dependencies

**Laravel Framework**:

- Illuminate\Foundation\Exceptions\Handler (base exception handler)
- Illuminate\Http\Request (request context)
- Illuminate\Http\Response (response generation)
- Illuminate\Validation\ValidationException (validation errors)
- Illuminate\Database\Eloquent\ModelNotFoundException (model not found)

**Symfony HTTP Kernel**:

- Symfony\Component\HttpKernel\Exception\HttpException (HTTP exceptions)
- Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException (403)
- Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException (401)
- Symfony\Component\HttpKernel\Exception\NotFoundHttpException (404)

**PHP Extensions**:

- json (JSON encoding/decoding)
- mbstring (string handling)

**Configuration**:

- APP_DEBUG environment variable (controls debug information)
- APP_ENV environment variable (determines logging behavior)
