# Design Document: Vehicle Domain API (Epic 4)

## Overview

The Vehicle Domain API provides endpoints for registering and listing vehicles owned by a customer. Vehicles are a prerequisite for appointment booking — every appointment must reference a vehicle. The domain enforces VIN format validation, ownership authorization, and soft-delete semantics consistent with the rest of the platform.

Two endpoints are exposed:

- `POST /api/v1/customers/{uuid}/vehicles` — register a vehicle under a customer
- `GET /api/v1/customers/{uuid}/vehicles` — list all vehicles for a customer

## Architecture

```mermaid
graph TD
    Client[API Client] -->|POST /api/v1/customers/:uuid/vehicles| StoreEndpoint[VehicleController::store]
    Client -->|GET /api/v1/customers/:uuid/vehicles| IndexEndpoint[VehicleController::index]

    StoreEndpoint -->|validates + authorizes| StoreRequest[StoreVehicleRequest]
    StoreRequest -->|calls| CustomerService[CustomerService::findByUuid]
    StoreRequest -->|calls| VehicleServiceAdd[VehicleService::addToCustomer]

    IndexEndpoint -->|ownership check| CustomerService
    IndexEndpoint -->|calls| VehicleServiceList[VehicleService::listForCustomer]

    CustomerService -->|reads| CustomerModel[(Customer Model)]
    VehicleServiceAdd -->|creates| VehicleModel[(Vehicle Model)]
    VehicleServiceList -->|reads| VehicleModel

    CustomerModel -->|persists to| Database[(MySQL customers table)]
    VehicleModel -->|persists to| Database2[(MySQL vehicles table)]
```

## Sequence Diagrams

### Add Vehicle Flow

```mermaid
sequenceDiagram
    participant Client
    participant Middleware
    participant StoreRequest
    participant Controller
    participant CustomerService
    participant VehicleService
    participant Database

    Client->>Middleware: POST /api/v1/customers/:uuid/vehicles
    Middleware->>StoreRequest: authorize() + validate()
    alt Customer role and UUID mismatch
        StoreRequest-->>Client: 403 Forbidden
    end
    alt Validation fails
        StoreRequest-->>Client: 422 Validation Error
    end
    StoreRequest->>Controller: store(validated data, uuid)
    Controller->>CustomerService: findByUuid(uuid)
    alt Customer not found or soft-deleted
        CustomerService-->>Client: 404 Not Found
    end
    CustomerService-->>Controller: Customer instance
    Controller->>VehicleService: addToCustomer(customer, data)
    VehicleService->>Database: INSERT INTO vehicles
    alt Duplicate VIN
        Database-->>Client: 422 vin already taken
    end
    Database-->>VehicleService: Vehicle record
    VehicleService-->>Controller: Vehicle instance
    Controller-->>Client: 201 VehicleResource
```

### List Vehicles Flow

```mermaid
sequenceDiagram
    participant Client
    participant Middleware
    participant Controller
    participant CustomerService
    participant VehicleService
    participant Database

    Client->>Middleware: GET /api/v1/customers/:uuid/vehicles
    Middleware->>Controller: index(uuid)
    Controller->>Controller: ownership check (customer role)
    alt Customer role and UUID mismatch
        Controller-->>Client: 403 Forbidden
    end
    Controller->>CustomerService: findByUuid(uuid)
    alt Customer not found or soft-deleted
        CustomerService-->>Client: 404 Not Found
    end
    CustomerService-->>Controller: Customer instance
    Controller->>VehicleService: listForCustomer(customer)
    VehicleService->>Database: SELECT * FROM vehicles WHERE customer_id = ? ORDER BY year DESC
    Database-->>VehicleService: Vehicle collection
    VehicleService-->>Controller: Collection
    Controller-->>Client: 200 VehicleResource collection
```

## Components and Interfaces

### Component 1: VehicleController

**Purpose**: Thin HTTP layer delegating to CustomerService and VehicleService

**Interface**:

```php
class VehicleController extends Controller
{
    public function __construct(
        private CustomerService $customerService,
        private VehicleService $vehicleService,
    ) {}

    public function store(StoreVehicleRequest $request, string $uuid): JsonResponse
    public function index(string $uuid): JsonResponse
}
```

**Responsibilities**:

- Resolve customer from route UUID (404 on miss)
- Enforce ownership on `index` (customer role can only list own vehicles)
- Delegate to VehicleService
- Return VehicleResource / VehicleResource::collection with correct status codes

### Component 2: VehicleService

**Purpose**: All vehicle domain business logic

**Interface**:

```php
class VehicleService
{
    public function addToCustomer(Customer $customer, array $data): Vehicle
    public function listForCustomer(Customer $customer): Collection
    public function findByUuid(string $uuid): Vehicle
    public function remove(Vehicle $vehicle): void
}
```

**Responsibilities**:

- Create vehicle records with UUID generation and VIN uppercasing
- List vehicles ordered by year descending
- Locate a vehicle by UUID (used by Epic 6 booking)
- Soft-delete a vehicle

### Component 3: StoreVehicleRequest

**Purpose**: Validates vehicle registration input and enforces authorization

**Interface**:

```php
class StoreVehicleRequest extends FormRequest
{
    public function authorize(): bool
    public function rules(): array
}
```

**Responsibilities**:

- Validate VIN format (17 chars, no I/O/Q, uppercase-insensitive)
- Enforce VIN uniqueness across non-deleted vehicles
- Validate make, model, year, license_plate
- Authorize: service_advisor always; customer only for own UUID

### Component 4: VehicleResource

**Purpose**: Transforms Vehicle model to JSON API response

**Interface**:

```php
class VehicleResource extends JsonResource
{
    public function toArray(Request $request): array
}
```

**Responsibilities**:

- Expose: uuid, vin, make, model, year, license_plate, created_at (ISO 8601)
- Hide: id, customer_id

## Data Models

### Vehicle Model

```php
class Vehicle extends Model
{
    use HasFactory, HasUuid, SoftDeletes;

    protected $fillable = ['uuid', 'customer_id', 'vin', 'make', 'model', 'year', 'license_plate'];
    protected $hidden   = ['id', 'customer_id'];
    protected $casts    = ['year' => 'integer'];

    // VIN uppercased on creating
    protected static function booted(): void { ... }

    public function customer(): BelongsTo
    public function appointments(): HasMany
}
```

**Database Schema** (`vehicles` table):

| Column        | Type              | Constraints                       |
| ------------- | ----------------- | --------------------------------- |
| id            | BIGINT UNSIGNED   | PK, auto-increment                |
| uuid          | CHAR(36)          | UNIQUE                            |
| customer_id   | BIGINT UNSIGNED   | FK → customers.id, CASCADE DELETE |
| vin           | VARCHAR(17)       | UNIQUE                            |
| make          | VARCHAR(100)      | NOT NULL                          |
| model         | VARCHAR(100)      | NOT NULL                          |
| year          | SMALLINT UNSIGNED | NOT NULL                          |
| license_plate | VARCHAR(20)       | NULLABLE                          |
| created_at    | TIMESTAMP         |                                   |
| updated_at    | TIMESTAMP         |                                   |
| deleted_at    | TIMESTAMP         | NULLABLE (soft delete)            |

**Indexes**: `idx_vin` on `vin`, `idx_customer_id` on `customer_id`

## Validation Rules

### StoreVehicleRequest::rules()

| Field         | Rules                                                                   |
| ------------- | ----------------------------------------------------------------------- |
| vin           | required, string, regex `/^[A-HJ-NPR-Z0-9]{17}$/i`, unique:vehicles,vin |
| make          | required, string, max:100                                               |
| model         | required, string, max:100                                               |
| year          | required, integer, min:1900, max: `date('Y') + 1`                       |
| license_plate | nullable, string, max:20                                                |

**VIN regex rationale**: Standard North American VIN excludes I, O, Q to avoid confusion with 1, 0, 0.

### StoreVehicleRequest::authorize()

```php
public function authorize(): bool
{
    $user = $this->user();
    if ($user->isServiceAdvisor()) return true;
    return $user->isCustomer() && $this->route('uuid') === $user->uuid;
}
```

## Authorization Model

| Role              | POST vehicle           | GET vehicles           |
| ----------------- | ---------------------- | ---------------------- |
| `customer`        | Own customer UUID only | Own customer UUID only |
| `service_advisor` | Any customer           | Any customer           |
| Unauthenticated   | 401                    | 401                    |

Authorization for `store` is handled in `StoreVehicleRequest::authorize()`.
Authorization for `index` is an inline guard in `VehicleController::index()` (no form request on GET).

## Key Design Decisions

### No vehicle-level cache

Vehicles are always fetched through a customer scope. Read frequency is low compared to availability slots. Cache overhead is not justified for MVP. `CustomerService::findByUuid()` already caches the customer lookup.

### VIN uppercasing in two places

The `Vehicle` model uppercases VIN in `booted()` as a safety net. `VehicleService::addToCustomer()` also calls `strtoupper()` explicitly. The validation regex is case-insensitive (`/i`) so lowercase input passes validation and gets normalized before persistence.

### `findByUuid` and `remove` added now (not in Epic 6)

Epic 6 (booking) needs to resolve a vehicle by UUID and verify it belongs to the booking customer. Adding these methods in Epic 4 avoids retrofitting the service later and keeps the domain complete.

### Ownership check in controller for `index`

GET requests have no form request, so the authorization guard lives directly in `VehicleController::index()` — consistent with the pattern used in `CustomerController::show()`.

## Example Usage

### Add Vehicle

```
POST /api/v1/customers/a3f2c8e1-4b5d-4c9a-8f7e-1a2b3c4d5e6f/vehicles
Authorization: Bearer {token}
Content-Type: application/json

{
  "vin": "1HGBH41JXMN109186",
  "make": "Honda",
  "model": "Civic",
  "year": 2021,
  "license_plate": "ABC-1234"
}

// 201 Created
{
  "data": {
    "uuid": "b5e3d9f2-6c7e-4d1b-9h8f-3c4d5e6f7g8h",
    "vin": "1HGBH41JXMN109186",
    "make": "Honda",
    "model": "Civic",
    "year": 2021,
    "license_plate": "ABC-1234",
    "created_at": "2026-03-22T04:30:00Z"
  }
}
```

### List Vehicles

```
GET /api/v1/customers/a3f2c8e1-4b5d-4c9a-8f7e-1a2b3c4d5e6f/vehicles
Authorization: Bearer {token}

// 200 OK
{
  "data": [
    {
      "uuid": "b5e3d9f2-6c7e-4d1b-9h8f-3c4d5e6f7g8h",
      "vin": "1HGBH41JXMN109186",
      "make": "Honda",
      "model": "Civic",
      "year": 2021,
      "license_plate": "ABC-1234",
      "created_at": "2026-03-22T04:30:00Z"
    }
  ]
}
```

### Error: Invalid VIN

```
// 422 Unprocessable Entity
{
  "type": "https://api.unified-scheduler.com/errors/validation",
  "title": "Validation Error",
  "status": 422,
  "detail": "The given data was invalid.",
  "errors": {
    "vin": ["The vin format is invalid."]
  }
}
```

### Error: Customer accessing another customer's vehicles

```
// 403 Forbidden
{
  "type": "https://api.unified-scheduler.com/errors/forbidden",
  "title": "Forbidden",
  "status": 403,
  "detail": "You do not have permission to access this resource."
}
```

## Error Handling

| Scenario                               | HTTP Status | Detail                        |
| -------------------------------------- | ----------- | ----------------------------- |
| Invalid VIN format                     | 422         | `errors.vin` field error      |
| Duplicate VIN                          | 422         | `errors.vin` uniqueness error |
| Year out of range                      | 422         | `errors.year` field error     |
| Customer not found / soft-deleted      | 404         | RFC 7807 not found            |
| Customer role accessing other customer | 403         | RFC 7807 forbidden            |
| Unauthenticated request                | 401         | RFC 7807 unauthorized         |

All errors follow RFC 7807 Problem Details format via the global exception handler in `bootstrap/app.php`.

## Testing Strategy

### Feature Tests (`tests/Feature/Vehicle/VehicleApiTest.php`)

**POST `/customers/{uuid}/vehicles`**:

- Valid payload → 201, correct resource shape
- VIN stored uppercase regardless of input case
- Duplicate VIN → 422 on `vin`
- Invalid VIN (wrong length, bad chars like I/O/Q) → 422
- Year below 1900 or above current year + 1 → 422
- Customer adds to another customer → 403
- Service advisor adds to any customer → 201
- Soft-deleted customer → 404
- `id` and `customer_id` absent from response

**GET `/customers/{uuid}/vehicles`**:

- Customer lists own vehicles → 200, array
- Customer lists another customer's vehicles → 403
- Service advisor lists any customer's vehicles → 200
- Soft-deleted customer → 404

## Dependencies

### Internal

- `app/Models/Vehicle.php` — already exists
- `app/Models/Customer.php` — already exists
- `app/Services/Domain/Customer/CustomerService.php` — `findByUuid()` used in controller
- `app/Traits/HasUuid.php` — UUID generation
- `bootstrap/app.php` — global exception handler (404, 403, 422)

### Database

- `vehicles` table migration already applied
- `customers` table must exist (FK constraint)

### Routes

Already registered in `routes/api.php`:

```php
Route::post('/{uuid}/vehicles', [VehicleController::class, 'store'])->name('vehicles.store');
Route::get('/{uuid}/vehicles',  [VehicleController::class, 'index'])->name('vehicles.index');
```

No route changes required.
