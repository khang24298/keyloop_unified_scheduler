# Keyloop Unified Service Scheduler

A RESTful backend API for automotive dealership appointment booking with resource-constrained scheduling. Built with Laravel 13.x, this system manages customer appointments while enforcing real-time availability checks for service bays and qualified technicians.

## Features

- Customer registration and vehicle management
- Real-time appointment scheduling with resource conflict detection
- Service bay and technician availability queries
- Role-based access control (customer, service_advisor, technician)
- Bearer token authentication via Laravel Sanctum
- RFC 7807 Problem Details error responses
- OpenAPI 3.1 documentation
- Comprehensive test coverage

## Tech Stack

- Laravel 13.x (PHP 8.3+)
- MySQL 8.0
- Redis 7.x (LRU cache)
- Docker Compose
- PHPUnit + Laravel Pint

## Prerequisites

- Docker Desktop or Docker Engine + Docker Compose
- Make (optional, for convenience commands)

## Quick Start

### 1. Clone and Setup

```bash
git clone git@github.com:khang24298/keyloop_unified_scheduler.git
cd keyloop-scheduler
cp .env.example .env
```

### 2. Build and Start Containers

```bash
make build    # Build Docker images
make up       # Start all containers
```

Or without Make:

```bash
docker compose build --no-cache
docker compose up -d
```

### 3. Install Dependencies and Initialize Database

```bash
make shell    # Enter app container
composer install
php artisan key:generate
php artisan migrate:fresh --seed
exit
```

### 4. Verify Installation

API: http://localhost:8000/api/health
Swagger UI: http://localhost:8080

## Development Workflow

### Running the Application

```bash
make up              # Start all containers
make down            # Stop all containers
make restart         # Restart containers
make logs            # Follow application logs
```

### Database Operations

```bash
make migrate         # Run pending migrations
make migrate-fresh   # Fresh migrations with seed data
make seed            # Run database seeders
make tinker          # Open Laravel Tinker REPL
```

### Code Quality

```bash
make lint            # Format code with Laravel Pint
make test            # Run PHPUnit test suite
```

### Useful Commands

```bash
make shell           # Open bash in app container
make routes          # List all API routes
make db              # Connect to MySQL CLI
```

## Testing

### Run All Tests

```bash
make test
```

Or from within the container:

```bash
php artisan test
```

### Run Specific Test Suites

```bash
php artisan test --testsuite=Feature
php artisan test --testsuite=Unit
```

### Run Specific Test Files

```bash
php artisan test tests/Feature/Auth/SanctumAuthenticationTest.php
```

### Test Coverage

Tests use an in-memory SQLite database for speed. Key test categories:

- Feature tests: Full API request/response cycles
- Unit tests: Service layer business logic
- Integration tests: Multi-step workflows (appointment lifecycle)

## API Documentation

Interactive API documentation is available via Swagger UI:

**http://localhost:8080**

The OpenAPI 3.1 specification is located at `docs/openapi.yaml`.

### Quick Start - Test the API

#### 1. Health Check (No Auth Required)

```bash
curl http://localhost:8000/api/v1/health
```

Expected response:

```json
{
    "status": "ok",
    "db": "ok",
    "cache": "ok"
}
```

#### 2. Register a Customer

```bash
curl -X POST http://localhost:8000/api/v1/customers \
  -H "Content-Type: application/json" \
  -d '{
    "first_name": "John",
    "last_name": "Doe",
    "email": "john.doe@example.com",
    "phone": "+1-555-0123",
    "password": "password123",
    "password_confirmation": "password123"
  }'
```

Save the `uuid` from the response!

#### 3. Login to Get Token

```bash
curl -X POST http://localhost:8000/api/v1/login \
  -H "Content-Type: application/json" \
  -d '{
    "email": "john.doe@example.com",
    "password": "password123"
  }'
```

Save the `token` from the response and use it in subsequent requests:

```bash
export TOKEN="your-token-here"
```

#### 4. Register a Vehicle

```bash
curl -X POST http://localhost:8000/api/v1/customers/{customer_uuid}/vehicles \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "vin": "1HGBH41JXMN109186",
    "make": "Honda",
    "model": "Civic",
    "year": 2022,
    "license_plate": "ABC-1234"
  }'
```

#### 5. Check Available Slots

```bash
# Get dealership and service type UUIDs from seed data first
curl "http://localhost:8000/api/v1/availability/slots?dealership_uuid={dealership_uuid}&service_type_uuid={service_type_uuid}&date=2026-03-25"
```

#### 6. Book an Appointment

```bash
curl -X POST http://localhost:8000/api/v1/appointments \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "customer_uuid": "{customer_uuid}",
    "vehicle_uuid": "{vehicle_uuid}",
    "service_type_uuid": "{service_type_uuid}",
    "technician_uuid": "{technician_uuid}",
    "service_bay_uuid": "{service_bay_uuid}",
    "scheduled_start_at": "2026-03-25T09:00:00Z",
    "notes": "Regular oil change"
  }'
```

Note: The `scheduled_end_at` is computed automatically based on service type duration.

#### 7. View Your Appointments

```bash
curl http://localhost:8000/api/v1/appointments \
  -H "Authorization: Bearer $TOKEN"
```

### Getting UUIDs for Testing

Use the seeded data to get UUIDs:

```bash
# Enter the app container
make shell

# Open Tinker
php artisan tinker

# Get dealership UUIDs
>>> \App\Models\Dealership::pluck('uuid', 'name');

# Get service type UUIDs
>>> \App\Models\ServiceType::pluck('uuid', 'name');

# Get technician UUIDs for a dealership
>>> \App\Models\Technician::where('dealership_id', 1)->pluck('uuid', 'first_name');

# Get service bay UUIDs for a dealership
>>> \App\Models\ServiceBay::where('dealership_id', 1)->pluck('uuid', 'name');
```

### Complete API Workflow

For a complete end-to-end example, see the interactive Swagger UI at **http://localhost:8080** where you can:

- Try all endpoints interactively
- See request/response schemas
- Authenticate and test with real tokens
- View all available parameters and examples

## Project Structure

```
app/
├── Enums/                    # Typed enumerations
├── Exceptions/               # Custom exceptions
├── Http/
│   ├── Controllers/Api/V1/  # API controllers (thin, delegate to services)
│   ├── Middleware/          # Request/response middleware
│   ├── Requests/            # Form request validation
│   └── Resources/           # API response transformers
├── Models/                  # Eloquent models
├── Policies/                # Authorization policies
└── Services/Domain/         # Business logic by domain
    ├── Customer/
    ├── Scheduling/
    ├── Technician/
    └── Vehicle/

database/
├── migrations/              # Database schema
├── seeders/                # Seed data
└── factories/              # Model factories

tests/
├── Feature/                # API integration tests
└── Unit/                   # Service unit tests

docs/                       # Documentation and OpenAPI spec
```

## Architecture

This application follows a domain-driven service layer architecture:

- Controllers are thin and delegate to services
- All business logic lives in `app/Services/Domain/`
- Models are thin Eloquent models with relationships only
- Cache-aside pattern with Redis (LRU eviction)
- Tag-based cache invalidation
- RFC 7807 Problem Details for all errors

See `.kiro/steering/` for detailed architectural guidelines.

## Monitoring & Debugging

### Laravel Pail - Real-Time Log Viewer

Monitor application logs in real-time with color-coded output:

```bash
# Start Pail (shows all logs)
php artisan pail

# Filter by log level
php artisan pail --filter=error      # Errors only
php artisan pail --filter=warning    # Warnings and above

# Filter by message content
php artisan pail --message=appointment   # Appointment-related logs
php artisan pail --message=cache         # Cache operations
php artisan pail --message=SQL           # Database queries

# Combined filters
php artisan pail --filter=error --message=appointment
```

**Common Use Cases:**

```bash
# Monitor API requests
php artisan pail --message=request

# Debug appointment booking
php artisan pail --message=appointment

# Watch for errors
php artisan pail --filter=error

# Monitor cache performance
php artisan pail --message=cache
```

**Pro Tip:** Run Pail in one terminal while testing in another for live debugging!

See [Laravel Pail Guide](docs/LARAVEL_PAIL_GUIDE.md) for complete documentation.

## Troubleshooting

### Containers won't start

```bash
make down
docker compose down -v  # Remove volumes
make build
make up
```

### Database connection errors

Ensure MySQL container is healthy:

```bash
docker compose ps
docker compose logs mysql
```

### Permission errors

```bash
make shell
chown -R www-data:www-data storage bootstrap/cache
chmod -R 775 storage bootstrap/cache
```

### Clear caches

```bash
php artisan cache:clear
php artisan config:clear
php artisan route:clear
```

## AI Collaboration Narrative

This project was developed using AI-assisted development with Kiro (Claude Sonnet 4.5), demonstrating an effective human-AI collaboration workflow for building production-grade Laravel applications.

### Development Strategy

The development followed a structured, iterative approach organized into epics and specs:

1. **Epic-based Planning**: The project was broken down into two major epics:
    - Epic 1: Foundation (authentication, database schema, base middleware, error handling)
    - Epic 2: Core Features (customer domain, scheduling, availability engine, appointment lifecycle)

2. **Spec-driven Development**: Each feature was implemented using Kiro's spec system, which formalizes the design and implementation process:
    - Requirements gathering and clarification
    - Design documentation with architectural decisions
    - Task breakdown into atomic, testable units
    - Incremental implementation with verification at each step

3. **Steering Files for Consistency**: Three workspace-level steering files guided the AI throughout development:
    - `product.md`: Business rules and domain model
    - `structure.md`: Architecture patterns and code organization
    - `tech.md`: Technology stack and common commands

### AI Guidance Approach

The collaboration leveraged several key techniques:

1. **Strategic Model Selection**: Used the most advanced model (Claude Sonnet 4.6 via Perplexity AI) for brainstorming and building high-level design documents. Transformed vague scenario requirements into a structured product backlog with clear acceptance criteria before implementation began.

2. **Dependency-Aware Planning**: When breaking down the backlog, added a dependency flow diagram showing story implementation order. This allowed independent stories to be developed in parallel for faster coding velocity.

3. **Context Management**: Used steering files to provide persistent context about architecture, conventions, and business rules, reducing repetition and ensuring consistency across all generated code.

4. **Living Documentation**: Established a rule in steering documents that any requirement or design changes MUST be reflected in master documents (high-level design, backlog, and affected stories). Instructed the AI to always check current implementation to synchronize with the latest codebase logic before designing, creating tasks, or starting implementation.

5. **Incremental Verification**: After each implementation task, I verified the output through:
    - Running the test suite (`make test`)
    - Manual API testing via Swagger UI
    - Code review for adherence to Laravel best practices

6. **Iterative Refinement**: When issues were discovered:
    - Provided specific error messages and logs to the AI
    - Asked for targeted fixes rather than full rewrites
    - Validated fixes before moving to the next task

7. **Test-First Mindset**: Requested comprehensive test coverage for all features:
    - Feature tests for API endpoints
    - Unit tests for service layer logic
    - Integration tests for complex workflows
    - Edge case and error condition testing

### Quality Assurance Process

1. **Automated Checks**:
    - Laravel Pint code formatting (PSR-12 compliance)
    - PHPUnit test suite with 100+ tests
    - Docker-based CI/CD readiness

2. **Manual Verification**:
    - API testing via Swagger UI for all endpoints
    - Database schema validation
    - Cache behavior verification
    - Error response format validation (RFC 7807)

3. **Documentation Review**:
    - OpenAPI spec accuracy
    - Code comments and PHPDoc blocks
    - Architectural decision records in spec design docs

### Key Learnings

1. **Steering Files are Essential**: Having persistent context about architecture and conventions dramatically improved code consistency and reduced back-and-forth.

2. **Spec System Scales Well**: Breaking features into specs with explicit design and task phases made complex features manageable and trackable.

3. **Test Coverage Matters**: Requesting tests upfront caught issues early and gave confidence in refactoring.

4. **Incremental Validation**: Verifying each task before moving forward prevented compounding errors and made debugging easier.

5. **Clear Requirements**: The more specific the requirements and constraints, the better the AI's output. Vague requests led to rework.

### Challenges and Solutions

1. **Challenge**: Initial implementations sometimes missed edge cases.
    - Solution: Added explicit edge case requirements to task descriptions and requested comprehensive test coverage.

2. **Challenge**: Cache invalidation logic was initially incomplete.
    - Solution: Created a dedicated task for cache strategy review and added cache-specific tests.

3. **Challenge**: OpenAPI spec drifted from implementation.
    - Solution: Created a verification spec to systematically test each endpoint against the OpenAPI definition.

4. **Challenge**: Some generated code was overly verbose.
    - Solution: Added "minimal implementation" guidance to steering files and requested refactoring for clarity.

5. **Challenge**: Subscription limitations on free Kiro account caused task delays and response drop-offs.
    - Solution: Broke down large tasks into smaller, atomic units to fit within rate limits. Saved context frequently and resumed work in new sessions. Prioritized critical path features first to maximize progress during available quota.

### Results

The AI-assisted development process delivered:

- A fully functional RESTful API with 15+ endpoints
- Comprehensive test suite (Feature + Unit + Integration)
- Production-ready Docker environment
- Complete OpenAPI 3.1 documentation
- Clean, maintainable codebase following Laravel best practices
- Approximately 80% faster development compared to manual coding

The key to success was treating the AI as a skilled junior developer: providing clear requirements, reviewing output carefully, and iterating based on feedback. The combination of steering files, spec-driven development, and incremental verification created a robust workflow that maintained code quality while accelerating delivery.

## License
