# Project Structure

## Architecture Pattern

Domain-driven service layer architecture with thin controllers and fat services. All business logic lives in `app/Services/Domain/`.

## Directory Organization

```
app/
├── Enums/                    # Typed enumerations (e.g., AppointmentStatus)
├── Exceptions/               # Custom exception classes
├── Http/
│   ├── Controllers/
│   │   └── Api/V1/          # Versioned API controllers (thin, delegate to services)
│   ├── Middleware/          # Request/response middleware
│   ├── Requests/            # Form request validation classes
│   └── Resources/           # API response transformers (JSON serialization)
├── Models/                  # Eloquent models (thin, no business logic)
├── Providers/               # Service providers
└── Services/
    └── Domain/              # Business logic organized by domain
        ├── Customer/        # Customer domain services
        ├── Scheduling/      # Appointment and availability services
        └── Vehicle/         # Vehicle domain services

database/
├── migrations/              # Database schema migrations (append-only)
├── seeders/                # Database seeders
└── factories/              # Model factories for testing

tests/
├── Feature/                # Integration/API tests
└── Unit/                   # Unit tests for services and models

docs/                       # Documentation and OpenAPI specs
routes/                     # Route definitions (api.php for API routes)
config/                     # Configuration files
```

## Code Organization Rules

### Controllers

- One controller method = one service method call = one Resource return
- No business logic in controllers
- No direct database queries in controllers
- No direct cache calls in controllers

### Services

- All business logic lives here
- Services are organized by domain (Customer, Scheduling, Vehicle)
- Services use Eloquent directly (no repository layer for MVP)
- Services handle cache invalidation
- All public methods have typed parameters and return types

### Models

- Thin Eloquent models with relationships only
- No business logic in models
- Use `HasUuid` trait for UUID generation
- Soft deletes on customer-facing entities
- FK constraints defined at database level

### Middleware Stack (Applied in Order)

1. `EnsureJsonResponse` — forces JSON responses
2. `SanitizeRequestInput` — trims whitespace, strips control characters
3. `ThrottleRequests` — rate limiting (60/min unauthenticated, 300/min authenticated)
4. `Authenticate` (Sanctum) — bearer token validation
5. `RoleMiddleware` — role-based authorization

## Naming Conventions

- **Routes**: `/api/v1/{resource}` (versioned, kebab-case)
- **Controllers**: `{Resource}Controller` (singular, PascalCase)
- **Services**: `{Domain}Service` (singular, PascalCase)
- **Models**: Singular PascalCase (e.g., `Appointment`, `ServiceBay`)
- **Migrations**: `{timestamp}_create_{table}_table.php` (plural table names)
- **API Resources**: `{Model}Resource` (singular, PascalCase)
- **Form Requests**: `{Action}{Model}Request` (e.g., `StoreAppointmentRequest`)

## Database Conventions

- All tables have `id` (BIGINT UNSIGNED auto-increment PK)
- All entities exposed via API have `uuid` (CHAR(36) UNIQUE)
- Foreign keys: `{table_singular}_id` (e.g., `customer_id`)
- Timestamps: `created_at`, `updated_at` (Laravel convention)
- Soft deletes: `deleted_at` (nullable timestamp)
- Status fields: Use ENUM backed by PHP enums
- Indexes: Prefix with `idx_` for clarity

## Testing Conventions

- Feature tests for API endpoints (full request/response cycle)
- Unit tests for service methods and complex business logic
- Use factories for test data generation
- Mock external dependencies in unit tests
- Test database uses SQLite in-memory (`:memory:`)

## Cache Strategy

- Cache-aside pattern (lazy load)
- Redis with LRU eviction policy
- Tag-based invalidation (e.g., `dealership:{uuid}`)
- TTLs defined in service layer (not hardcoded)
- Cache keys: `{domain}:{identifier}:{context}` (e.g., `slots:dealership-uuid:service-type-uuid:date`)

## Error Handling

- All errors follow RFC 7807 Problem Details format
- Custom exceptions for domain errors (e.g., `SlotUnavailableException`)
- Global exception handler in `bootstrap/app.php`
- Validation errors return 422 with field-level errors
- Not found errors return 404
- Conflict errors return 409
- Authorization errors return 403
