# Design Document: Database Schema & Migrations

## Overview

This design establishes the complete database schema for the Keyloop Unified Service Scheduler. The schema supports resource-constrained appointment booking where customers book service appointments for vehicles at dealerships, with real-time availability checks for both service bays and qualified technicians.

The design implements 10 core tables with proper foreign key constraints, performance indexes, and extensibility patterns (EAV tables). All customer-facing entities use soft deletes, while operational resources use status fields. Every entity exposed via API has a UUID column for external identification, never exposing integer primary keys.

This is EPIC 2 from the product backlog, building on the completed EPIC 1 (Foundation & Infrastructure) which established Docker, middleware, health checks, RFC 7807 exception handling, and Sanctum authentication.

## Architecture

### Entity Relationship Diagram

```mermaid
erDiagram
    customers ||--o{ customer_preferences : "has preferences"
    customers ||--o{ vehicles : "owns"
    customers ||--o{ appointments : "books"

    dealerships ||--o{ service_bays : "has"
    dealerships ||--o{ technicians : "employs"
    dealerships ||--o{ appointments : "hosts"

    service_types ||--o{ technician_specializations : "requires"
    service_types ||--o{ appointments : "defines service"

    technicians ||--o{ technician_specializations : "qualified for"
    technicians ||--o{ appointments : "performs"

    service_bays ||--o{ appointments : "allocated to"

    vehicles ||--o{ appointments : "serviced in"

    appointments ||--o{ appointment_metadata : "has metadata"
```

### Table Dependencies (Migration Order)

```mermaid
graph TD
    A[customers] --> B[customer_preferences]
    A --> C[vehicles]
    D[dealerships] --> E[service_bays]
    D --> F[technicians]
    G[service_types] --> H[technician_specializations]
    F --> H
    A --> I[appointments]
    C --> I
    D --> I
    G --> I
    F --> I
    E --> I
    I --> J[appointment_metadata]
```

**Migration Execution Order:**

1. `create_customers_table`
2. `create_customer_preferences_table`
3. `create_vehicles_table`
4. `create_dealerships_table`
5. `create_service_types_table`
6. `create_service_bays_table`
7. `create_technicians_table`
8. `create_technician_specializations_table`
9. `create_appointments_table`
10. `create_appointment_metadata_table`

## Components and Interfaces

### Core Reference Tables

#### Dealerships

**Purpose**: Anchor for all dealership-scoped resources (bays, technicians, appointments)

**Responsibilities**:

- Store dealership location and contact information
- Provide timezone context for business hours (future use)
- Serve as FK parent for service_bays, technicians, appointments

#### Service Types

**Purpose**: Catalog of available services with estimated durations

**Responsibilities**:

- Define service offerings (Oil Change, Brake Service, etc.)
- Store estimated duration for scheduling calculations
- Link to technician qualifications via specializations

### Customer Domain Tables

#### Customers

**Purpose**: Customer profile storage with soft delete support

**Responsibilities**:

- Store customer contact information
- Support soft delete for data retention compliance
- Parent for vehicles and appointments

#### Customer Preferences (EAV)

**Purpose**: Extensible key-value storage for customer attributes

**Responsibilities**:

- Allow adding custom customer attributes without schema changes
- Support preferences like "preferred_contact_method", "marketing_opt_in"
- Cascade delete when customer is deleted

### Vehicle Domain Tables

#### Vehicles

**Purpose**: Store customer vehicle information with VIN validation

**Responsibilities**:

- Link vehicles to customer owners
- Enforce VIN uniqueness and format (17 alphanumeric characters)
- Support soft delete for historical data retention
- Serve as FK parent for appointments

### Resource Domain Tables

#### Service Bays

**Purpose**: Physical service bay resources at dealerships

**Responsibilities**:

- Track bay availability by status (active, maintenance, inactive)
- Scope bays to specific dealerships
- Support bay type classification (general, electric, bodywork)
- NO soft delete - use status field for operational control

#### Technicians

**Purpose**: Technician workforce at dealerships

**Responsibilities**:

- Store technician contact and employment information
- Track technician availability by status (active, on_leave, inactive)
- Scope technicians to specific dealerships
- NO soft delete - use status field for operational control

#### Technician Specializations (Junction Table)

**Purpose**: Many-to-many relationship between technicians and service types

**Responsibilities**:

- Define which service types each technician is qualified to perform
- Enforce uniqueness (one specialization record per technician-service pair)
- Cascade delete when technician or service type is removed

### Scheduling Domain Tables

#### Appointments

**Purpose**: Core booking records with extensive indexing for performance

**Responsibilities**:

- Store confirmed appointment bookings
- Enforce resource constraints via FK relationships
- Support soft delete for cancellation history
- Enable fast overlap queries via composite indexes
- Track appointment lifecycle via status enum

#### Appointment Metadata (EAV)

**Purpose**: Extensible key-value storage for appointment attributes

**Responsibilities**:

- Allow adding custom appointment attributes without schema changes
- Support metadata like "customer_notes", "internal_flags", "parts_ordered"
- Cascade delete when appointment is deleted

## Data Models

### Table: customers

```sql
CREATE TABLE customers (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    uuid CHAR(36) NOT NULL UNIQUE,
    first_name VARCHAR(100) NOT NULL,
    last_name VARCHAR(100) NOT NULL,
    email VARCHAR(255) NOT NULL UNIQUE,
    phone VARCHAR(30) NOT NULL,
    created_at TIMESTAMP NULL,
    updated_at TIMESTAMP NULL,
    deleted_at TIMESTAMP NULL,

    INDEX idx_uuid (uuid),
    INDEX idx_email (email),
    INDEX idx_deleted_at (deleted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

**Validation Rules**:

- `first_name`, `last_name`: Required, max 100 characters
- `email`: Required, valid email format, unique across non-deleted records
- `phone`: Required, max 30 characters
- `uuid`: Auto-generated on model creation via HasUuid trait

**Soft Delete Behavior**: When deleted, `deleted_at` is set to current timestamp. Soft-deleted customers are excluded from all queries by default via Eloquent global scope.

### Table: customer_preferences

```sql
CREATE TABLE customer_preferences (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    customer_id BIGINT UNSIGNED NOT NULL,
    key VARCHAR(100) NOT NULL,
    value TEXT NULL,

    UNIQUE KEY idx_customer_key (customer_id, key),
    CONSTRAINT fk_customer_preferences_customer
        FOREIGN KEY (customer_id)
        REFERENCES customers(id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

**Validation Rules**:

- `key`: Required, max 100 characters, unique per customer
- `value`: Optional text field
- Composite unique constraint prevents duplicate keys per customer

### Table: vehicles

```sql
CREATE TABLE vehicles (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    uuid CHAR(36) NOT NULL UNIQUE,
    customer_id BIGINT UNSIGNED NOT NULL,
    vin VARCHAR(17) NOT NULL UNIQUE,
    make VARCHAR(100) NOT NULL,
    model VARCHAR(100) NOT NULL,
    year SMALLINT UNSIGNED NOT NULL,
    license_plate VARCHAR(20) NULL,
    created_at TIMESTAMP NULL,
    updated_at TIMESTAMP NULL,
    deleted_at TIMESTAMP NULL,

    INDEX idx_uuid (uuid),
    INDEX idx_vin (vin),
    INDEX idx_customer_id (customer_id),
    INDEX idx_deleted_at (deleted_at),

    CONSTRAINT fk_vehicles_customer
        FOREIGN KEY (customer_id)
        REFERENCES customers(id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

**Validation Rules**:

- `vin`: Required, exactly 17 alphanumeric characters (ISO 3779), stored uppercase, unique
- `make`, `model`: Required, max 100 characters
- `year`: Required, SMALLINT UNSIGNED (1900-2155 range)
- `license_plate`: Optional, max 20 characters

**VIN Format**: Regex `^[A-HJ-NPR-Z0-9]{17}$` (excludes I, O, Q to avoid confusion)

### Table: dealerships

```sql
CREATE TABLE dealerships (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    uuid CHAR(36) NOT NULL UNIQUE,
    name VARCHAR(255) NOT NULL,
    address VARCHAR(500) NULL,
    city VARCHAR(100) NULL,
    phone VARCHAR(30) NULL,
    timezone VARCHAR(50) NOT NULL DEFAULT 'UTC',
    created_at TIMESTAMP NULL,
    updated_at TIMESTAMP NULL,

    INDEX idx_uuid (uuid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

**Validation Rules**:

- `name`: Required, max 255 characters
- `timezone`: Required, valid timezone identifier (e.g., 'America/New_York'), defaults to 'UTC'
- NO soft delete - dealerships are permanent operational data

### Table: service_types

```sql
CREATE TABLE service_types (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    uuid CHAR(36) NOT NULL UNIQUE,
    name VARCHAR(255) NOT NULL,
    description TEXT NULL,
    estimated_duration_minutes SMALLINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NULL,
    updated_at TIMESTAMP NULL,

    INDEX idx_uuid (uuid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

**Validation Rules**:

- `name`: Required, max 255 characters (e.g., "Oil Change", "Brake Service")
- `estimated_duration_minutes`: Required, SMALLINT UNSIGNED (1-65535 minutes)
- NO soft delete - service types are permanent catalog data

### Table: service_bays

```sql
CREATE TABLE service_bays (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    uuid CHAR(36) NOT NULL UNIQUE,
    dealership_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(100) NOT NULL,
    bay_type VARCHAR(50) NULL,
    status ENUM('active', 'maintenance', 'inactive') NOT NULL DEFAULT 'active',
    created_at TIMESTAMP NULL,
    updated_at TIMESTAMP NULL,

    INDEX idx_uuid (uuid),
    INDEX idx_dealership_status (dealership_id, status),

    CONSTRAINT fk_service_bays_dealership
        FOREIGN KEY (dealership_id)
        REFERENCES dealerships(id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

**Validation Rules**:

- `name`: Required, max 100 characters (e.g., "Bay 1", "Bay A")
- `bay_type`: Optional, max 50 characters (e.g., "general", "electric", "bodywork")
- `status`: Required enum, defaults to 'active'
- NO soft delete - use status field instead

**Status Field Strategy**:

- `active`: Bay is available for booking
- `maintenance`: Bay is temporarily unavailable
- `inactive`: Bay is permanently closed (but record preserved)

### Table: technicians

```sql
CREATE TABLE technicians (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    uuid CHAR(36) NOT NULL UNIQUE,
    dealership_id BIGINT UNSIGNED NOT NULL,
    first_name VARCHAR(100) NOT NULL,
    last_name VARCHAR(100) NOT NULL,
    email VARCHAR(255) NULL UNIQUE,
    status ENUM('active', 'on_leave', 'inactive') NOT NULL DEFAULT 'active',
    created_at TIMESTAMP NULL,
    updated_at TIMESTAMP NULL,

    INDEX idx_uuid (uuid),
    INDEX idx_dealership_status (dealership_id, status),
    INDEX idx_email (email),

    CONSTRAINT fk_technicians_dealership
        FOREIGN KEY (dealership_id)
        REFERENCES dealerships(id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

**Validation Rules**:

- `first_name`, `last_name`: Required, max 100 characters
- `email`: Optional, valid email format, unique if provided
- `status`: Required enum, defaults to 'active'
- NO soft delete - use status field instead

**Status Field Strategy**:

- `active`: Technician is available for booking
- `on_leave`: Technician is temporarily unavailable (vacation, sick leave)
- `inactive`: Technician no longer employed (but record preserved for historical appointments)

### Table: technician_specializations

```sql
CREATE TABLE technician_specializations (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    technician_id BIGINT UNSIGNED NOT NULL,
    service_type_id BIGINT UNSIGNED NOT NULL,

    UNIQUE KEY idx_tech_service (technician_id, service_type_id),
    INDEX idx_service_type (service_type_id),

    CONSTRAINT fk_tech_spec_technician
        FOREIGN KEY (technician_id)
        REFERENCES technicians(id)
        ON DELETE CASCADE,
    CONSTRAINT fk_tech_spec_service_type
        FOREIGN KEY (service_type_id)
        REFERENCES service_types(id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

**Validation Rules**:

- Composite unique constraint prevents duplicate specializations
- Both FKs cascade delete to maintain referential integrity
- A technician can have multiple specializations (many-to-many)

### Table: appointments (Most Critical - Heavily Indexed)

```sql
CREATE TABLE appointments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    uuid CHAR(36) NOT NULL UNIQUE,
    customer_id BIGINT UNSIGNED NOT NULL,
    vehicle_id BIGINT UNSIGNED NOT NULL,
    dealership_id BIGINT UNSIGNED NOT NULL,
    service_type_id BIGINT UNSIGNED NOT NULL,
    technician_id BIGINT UNSIGNED NOT NULL,
    service_bay_id BIGINT UNSIGNED NOT NULL,
    scheduled_start_at DATETIME NOT NULL,
    scheduled_end_at DATETIME NOT NULL,
    status ENUM('pending', 'confirmed', 'in_progress', 'completed', 'cancelled')
        NOT NULL DEFAULT 'confirmed',
    notes TEXT NULL,
    created_at TIMESTAMP NULL,
    updated_at TIMESTAMP NULL,
    deleted_at TIMESTAMP NULL,

    UNIQUE INDEX idx_uuid (uuid),
    INDEX idx_bay_window (service_bay_id, scheduled_start_at, scheduled_end_at),
    INDEX idx_tech_window (technician_id, scheduled_start_at, scheduled_end_at),
    INDEX idx_dealer_date (dealership_id, scheduled_start_at, status),
    INDEX idx_customer_appt (customer_id, status),
    INDEX idx_deleted_at (deleted_at),

    CONSTRAINT fk_appointments_customer
        FOREIGN KEY (customer_id)
        REFERENCES customers(id)
        ON DELETE RESTRICT,
    CONSTRAINT fk_appointments_vehicle
        FOREIGN KEY (vehicle_id)
        REFERENCES vehicles(id)
        ON DELETE RESTRICT,
    CONSTRAINT fk_appointments_dealership
        FOREIGN KEY (dealership_id)
        REFERENCES dealerships(id)
        ON DELETE RESTRICT,
    CONSTRAINT fk_appointments_service_type
        FOREIGN KEY (service_type_id)
        REFERENCES service_types(id)
        ON DELETE RESTRICT,
    CONSTRAINT fk_appointments_technician
        FOREIGN KEY (technician_id)
        REFERENCES technicians(id)
        ON DELETE RESTRICT,
    CONSTRAINT fk_appointments_service_bay
        FOREIGN KEY (service_bay_id)
        REFERENCES service_bays(id)
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

**Validation Rules**:

- All FK fields: Required, must reference existing records
- `scheduled_start_at`, `scheduled_end_at`: Required, DATETIME in UTC
- `status`: Required enum, defaults to 'confirmed'
- `notes`: Optional text field

**Critical Indexes Explained**:

1. `idx_bay_window`: Enables fast overlap queries for bay availability
2. `idx_tech_window`: Enables fast overlap queries for technician availability
3. `idx_dealer_date`: Supports dealership availability queries filtered by date and status
4. `idx_customer_appt`: Supports customer appointment list queries
5. `idx_uuid`: Unique index for API lookups by UUID

**FK Constraint Strategy**: All FKs use `ON DELETE RESTRICT` to prevent accidental deletion of referenced records while appointments exist.

### Table: appointment_metadata

```sql
CREATE TABLE appointment_metadata (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    appointment_id BIGINT UNSIGNED NOT NULL,
    key VARCHAR(100) NOT NULL,
    value TEXT NULL,

    UNIQUE KEY idx_appointment_key (appointment_id, key),

    CONSTRAINT fk_appointment_metadata_appointment
        FOREIGN KEY (appointment_id)
        REFERENCES appointments(id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

**Validation Rules**:

- `key`: Required, max 100 characters, unique per appointment
- `value`: Optional text field
- Composite unique constraint prevents duplicate keys per appointment

## Index Strategy

### Why These Specific Indexes?

**Overlap Query Performance**: The most critical queries in the system are overlap detection queries for availability checking:

```sql
-- Bay overlap query (uses idx_bay_window)
SELECT * FROM appointments
WHERE service_bay_id = ?
  AND scheduled_start_at < ?
  AND scheduled_end_at > ?
  AND status IN ('pending', 'confirmed', 'in_progress')
  AND deleted_at IS NULL;

-- Technician overlap query (uses idx_tech_window)
SELECT * FROM appointments
WHERE technician_id = ?
  AND scheduled_start_at < ?
  AND scheduled_end_at > ?
  AND status IN ('pending', 'confirmed', 'in_progress')
  AND deleted_at IS NULL;
```

**Composite Index Order**: The indexes are ordered `(resource_id, start_time, end_time)` because:

1. Filter by specific resource first (highest selectivity)
2. Then filter by time range (range scan on indexed columns)
3. MySQL can use the index for both WHERE and ORDER BY clauses

**Dealership Availability Index**: `idx_dealer_date` supports queries like "show all appointments for dealership X on date Y with status Z" for availability slot generation.

**Customer Appointment List Index**: `idx_customer_appt` supports customer-facing queries like "show my confirmed appointments" with efficient filtering.

## Soft Delete vs Status Field Strategy

### Soft Delete (deleted_at column)

**Applied to**: `customers`, `vehicles`, `appointments`

**Rationale**: These are customer-facing entities where:

- Data retention is required for compliance (GDPR right to erasure)
- Historical records must be preserved for auditing
- "Deletion" is a user-initiated action that should be reversible
- Soft-deleted records should be invisible to normal queries

**Implementation**: Eloquent global scope automatically filters `WHERE deleted_at IS NULL` on all queries unless explicitly including trashed records.

### Status Field (ENUM column)

**Applied to**: `dealerships`, `service_types`, `service_bays`, `technicians`

**Rationale**: These are operational resources where:

- "Inactive" is a business state, not a deletion
- Historical appointments must still reference these resources
- Administrators need to see inactive resources for reporting
- Status transitions are part of normal operations (e.g., bay goes to maintenance)

**Implementation**: Queries explicitly filter by status (e.g., `WHERE status = 'active'`) when checking availability.

### Why Not Both?

Mixing soft deletes and status fields on the same table creates confusion:

- Is an inactive record also soft-deleted?
- Should queries filter by both?
- What does "restore" mean for a soft-deleted inactive record?

**Decision**: Use ONE pattern per table based on the entity's nature (user data vs operational resource).

## EAV Pattern Justification

### Why EAV for Preferences and Metadata?

**Problem**: Different customers/appointments may need different custom attributes:

- Customer preferences: "preferred_contact_method", "marketing_opt_in", "loyalty_program_id"
- Appointment metadata: "parts_ordered", "loaner_car_provided", "warranty_claim_number"

**Alternative 1 - JSON Column**: Store all custom data in a single JSON column

- ❌ No referential integrity
- ❌ Difficult to query specific keys
- ❌ No indexing on individual keys

**Alternative 2 - Add Columns**: Add new columns to main table as needed

- ❌ Requires schema migrations for every new attribute
- ❌ Leads to sparse tables with many NULL values
- ❌ Slow ALTER TABLE on large tables

**Chosen Solution - EAV Tables**: Separate key-value tables with FKs

- ✅ Extensible without schema changes
- ✅ Referential integrity via FK constraints
- ✅ Can index on (entity_id, key) for fast lookups
- ✅ Cascade delete maintains data consistency
- ⚠️ Trade-off: Slightly more complex queries (JOIN required)

## Error Handling

### Foreign Key Constraint Violations

**Scenario**: Attempting to create appointment with non-existent customer_id

**Response**: 422 Unprocessable Entity with field-level error

```json
{
    "type": "https://api.unified-scheduler.com/errors/validation-failed",
    "title": "Validation Failed",
    "status": 422,
    "errors": {
        "customer_uuid": ["The selected customer does not exist."]
    }
}
```

### Unique Constraint Violations

**Scenario**: Attempting to register vehicle with duplicate VIN

**Response**: 422 Unprocessable Entity

```json
{
    "type": "https://api.unified-scheduler.com/errors/validation-failed",
    "title": "Validation Failed",
    "status": 422,
    "errors": {
        "vin": ["The VIN has already been registered."]
    }
}
```

### Soft Delete Handling

**Scenario**: Attempting to access soft-deleted customer

**Response**: 404 Not Found (soft-deleted records are treated as non-existent)

```json
{
    "type": "https://api.unified-scheduler.com/errors/not-found",
    "title": "Resource Not Found",
    "status": 404,
    "detail": "Customer not found."
}
```

### Migration Rollback Errors

**Scenario**: Migration fails due to existing data constraint

**Recovery**:

1. Identify conflicting data via error message
2. Clean up data manually or via seeder
3. Re-run migration
4. All migrations include proper `down()` methods for rollback

## Testing Strategy

### Unit Testing Approach

**Model Relationship Tests**:

- Verify all Eloquent relationships return correct model types
- Test cascade delete behavior on EAV tables
- Test soft delete scopes exclude trashed records
- Test UUID auto-generation on model creation

**Example Test Cases**:

```php
// Customer has many vehicles
$customer = Customer::factory()->create();
$vehicle = Vehicle::factory()->for($customer)->create();
$this->assertTrue($customer->vehicles->contains($vehicle));

// Soft delete cascades to preferences
$customer = Customer::factory()->has(CustomerPreference::factory()->count(3))->create();
$customer->delete();
$this->assertEquals(0, CustomerPreference::where('customer_id', $customer->id)->count());

// UUID auto-generated
$customer = Customer::factory()->create(['uuid' => null]);
$this->assertNotNull($customer->uuid);
$this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $customer->uuid);
```

### Integration Testing Approach

**Migration Tests**:

- Test migrations run cleanly on fresh database
- Test rollback functionality for each migration
- Test foreign key constraints are enforced at database level
- Test indexes are created correctly

**Example Test Cases**:

```php
// FK constraint enforced
$this->expectException(QueryException::class);
Vehicle::create([
    'customer_id' => 99999, // non-existent
    'vin' => '1HGBH41JXMN109186',
    'make' => 'Honda',
    'model' => 'Civic',
    'year' => 2022,
]);

// Unique constraint enforced
$vehicle1 = Vehicle::factory()->create(['vin' => 'ABC12345678901234']);
$this->expectException(QueryException::class);
Vehicle::factory()->create(['vin' => 'ABC12345678901234']);

// Index exists
$indexes = DB::select("SHOW INDEX FROM appointments WHERE Key_name = 'idx_bay_window'");
$this->assertCount(3, $indexes); // Composite index has 3 columns
```

### Property-Based Testing Approach

**Property Test Library**: Not applicable for schema design (property-based testing is for algorithmic logic)

**Alternative**: Use database schema inspection tests to verify structure matches design:

```php
// Verify column types
$columns = DB::select("DESCRIBE appointments");
$uuidColumn = collect($columns)->firstWhere('Field', 'uuid');
$this->assertEquals('char(36)', $uuidColumn->Type);
$this->assertEquals('UNI', $uuidColumn->Key);
```

## Performance Considerations

### Query Optimization

**Overlap Detection Performance**: The most frequent queries are overlap checks for availability. With proper indexing:

- Expected query time: <10ms for tables with <100K appointments
- Index selectivity: `service_bay_id` or `technician_id` reduces result set by ~99%
- Range scan on time columns uses index efficiently

**Index Maintenance Overhead**:

- 5 indexes on appointments table adds ~15% write overhead
- Trade-off is acceptable given read-heavy workload (availability checks >> bookings)
- Composite indexes are more efficient than multiple single-column indexes

**Soft Delete Performance**:

- `deleted_at IS NULL` filter uses index efficiently
- Periodic cleanup of old soft-deleted records recommended (e.g., purge after 7 years)

### Scaling Considerations

**Partitioning Strategy** (Future):

- When appointments table exceeds 10M rows, consider partitioning by `RANGE(YEAR(scheduled_start_at))`
- Keeps current year's data in hot partition
- Historical data in cold partitions

**Read Replica** (Future):

- Availability queries can be routed to read replica
- Booking mutations go to primary
- Replication lag <100ms acceptable for availability checks

**Sharding Strategy** (Future):

- Shard by `dealership_id` if single database becomes bottleneck
- Each dealership's data is independent (no cross-dealership queries)

## Security Considerations

### SQL Injection Prevention

**Approach**: All queries use Eloquent ORM or Query Builder with parameter binding

- Never concatenate user input into SQL strings
- Eloquent automatically escapes all bound parameters
- FormRequest validation ensures input types match expected database types

### Mass Assignment Protection

**Approach**: All models use explicit `$fillable` arrays

- Never use `$guarded = []` without explicit `$fillable`
- UUID generation happens in model boot method, not via mass assignment
- Integer `id` is never fillable

**Example**:

```php
class Customer extends Model
{
    protected $fillable = [
        'first_name',
        'last_name',
        'email',
        'phone',
    ];
    // 'id' and 'uuid' are NOT fillable
}
```

### Foreign Key Integrity

**Approach**: All FK constraints defined at database level

- Prevents orphaned records even if application logic fails
- `ON DELETE RESTRICT` on appointments prevents accidental data loss
- `ON DELETE CASCADE` on EAV tables maintains consistency

### Sensitive Data

**Not Stored**: Credit card numbers, SSNs, passwords (except hashed in users table)
**Stored**: Email, phone, VIN (required for business operations)
**Future**: Consider encryption at rest for PII fields if compliance requires

## Dependencies

### Laravel Framework

- **Laravel 13.x**: Core framework with Eloquent ORM
- **Laravel Migrations**: Schema builder for database versioning
- **Laravel Sanctum**: Authentication (users table already exists from EPIC 1)

### Database

- **MySQL 8.0**: Primary data store with InnoDB engine
- **InnoDB Storage Engine**: ACID compliance, row-level locking, foreign key support

### PHP Extensions

- **PDO MySQL**: Database driver
- **mbstring**: String handling for UTF-8 support

### Development Tools

- **Laravel Factories**: Test data generation
- **PHPUnit**: Testing framework
- **Laravel Telescope**: Query monitoring during development

---

## Low-Level Design: Migrations

### Migration 1: Create Customers Table

**File**: `database/migrations/2026_03_22_100001_create_customers_table.php`

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->string('first_name', 100);
            $table->string('last_name', 100);
            $table->string('email', 255)->unique();
            $table->string('phone', 30);
            $table->timestamps();
            $table->softDeletes();

            // Indexes
            $table->index('uuid', 'idx_uuid');
            $table->index('email', 'idx_email');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customers');
    }
};
```

### Migration 2: Create Customer Preferences Table

**File**: `database/migrations/2026_03_22_100002_create_customer_preferences_table.php`

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')
                ->constrained('customers')
                ->onDelete('cascade');
            $table->string('key', 100);
            $table->text('value')->nullable();

            // Composite unique constraint
            $table->unique(['customer_id', 'key'], 'idx_customer_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_preferences');
    }
};
```

### Migration 3: Create Vehicles Table

**File**: `database/migrations/2026_03_22_100003_create_vehicles_table.php`

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vehicles', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->foreignId('customer_id')
                ->constrained('customers')
                ->onDelete('cascade');
            $table->string('vin', 17)->unique();
            $table->string('make', 100);
            $table->string('model', 100);
            $table->unsignedSmallInteger('year');
            $table->string('license_plate', 20)->nullable();
            $table->timestamps();
            $table->softDeletes();

            // Indexes
            $table->index('uuid', 'idx_uuid');
            $table->index('vin', 'idx_vin');
            $table->index('customer_id', 'idx_customer_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicles');
    }
};
```

### Migration 4: Create Dealerships Table

**File**: `database/migrations/2026_03_22_100004_create_dealerships_table.php`

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dealerships', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->string('name', 255);
            $table->string('address', 500)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('timezone', 50)->default('UTC');
            $table->timestamps();

            // Indexes
            $table->index('uuid', 'idx_uuid');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dealerships');
    }
};
```

### Migration 5: Create Service Types Table

**File**: `database/migrations/2026_03_22_100005_create_service_types_table.php`

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_types', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->string('name', 255);
            $table->text('description')->nullable();
            $table->unsignedSmallInteger('estimated_duration_minutes');
            $table->timestamps();

            // Indexes
            $table->index('uuid', 'idx_uuid');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_types');
    }
};
```

### Migration 6: Create Service Bays Table

**File**: `database/migrations/2026_03_22_100006_create_service_bays_table.php`

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_bays', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->foreignId('dealership_id')
                ->constrained('dealerships')
                ->onDelete('cascade');
            $table->string('name', 100);
            $table->string('bay_type', 50)->nullable();
            $table->enum('status', ['active', 'maintenance', 'inactive'])
                ->default('active');
            $table->timestamps();

            // Indexes
            $table->index('uuid', 'idx_uuid');
            $table->index(['dealership_id', 'status'], 'idx_dealership_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_bays');
    }
};
```

### Migration 7: Create Technicians Table

**File**: `database/migrations/2026_03_22_100007_create_technicians_table.php`

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('technicians', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->foreignId('dealership_id')
                ->constrained('dealerships')
                ->onDelete('cascade');
            $table->string('first_name', 100);
            $table->string('last_name', 100);
            $table->string('email', 255)->nullable()->unique();
            $table->enum('status', ['active', 'on_leave', 'inactive'])
                ->default('active');
            $table->timestamps();

            // Indexes
            $table->index('uuid', 'idx_uuid');
            $table->index(['dealership_id', 'status'], 'idx_dealership_status');
            $table->index('email', 'idx_email');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('technicians');
    }
};
```

### Migration 8: Create Technician Specializations Table

**File**: `database/migrations/2026_03_22_100008_create_technician_specializations_table.php`

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('technician_specializations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('technician_id')
                ->constrained('technicians')
                ->onDelete('cascade');
            $table->foreignId('service_type_id')
                ->constrained('service_types')
                ->onDelete('cascade');

            // Composite unique constraint
            $table->unique(['technician_id', 'service_type_id'], 'idx_tech_service');
            $table->index('service_type_id', 'idx_service_type');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('technician_specializations');
    }
};
```

### Migration 9: Create Appointments Table

**File**: `database/migrations/2026_03_22_100009_create_appointments_table.php`

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('appointments', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->foreignId('customer_id')
                ->constrained('customers')
                ->onDelete('restrict');
            $table->foreignId('vehicle_id')
                ->constrained('vehicles')
                ->onDelete('restrict');
            $table->foreignId('dealership_id')
                ->constrained('dealerships')
                ->onDelete('restrict');
            $table->foreignId('service_type_id')
                ->constrained('service_types')
                ->onDelete('restrict');
            $table->foreignId('technician_id')
                ->constrained('technicians')
                ->onDelete('restrict');
            $table->foreignId('service_bay_id')
                ->constrained('service_bays')
                ->onDelete('restrict');
            $table->dateTime('scheduled_start_at');
            $table->dateTime('scheduled_end_at');
            $table->enum('status', [
                'pending',
                'confirmed',
                'in_progress',
                'completed',
                'cancelled'
            ])->default('confirmed');
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            // Critical performance indexes
            $table->index('uuid', 'idx_uuid');
            $table->index(
                ['service_bay_id', 'scheduled_start_at', 'scheduled_end_at'],
                'idx_bay_window'
            );
            $table->index(
                ['technician_id', 'scheduled_start_at', 'scheduled_end_at'],
                'idx_tech_window'
            );
            $table->index(
                ['dealership_id', 'scheduled_start_at', 'status'],
                'idx_dealer_date'
            );
            $table->index(['customer_id', 'status'], 'idx_customer_appt');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('appointments');
    }
};
```

### Migration 10: Create Appointment Metadata Table

**File**: `database/migrations/2026_03_22_100010_create_appointment_metadata_table.php`

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('appointment_metadata', function (Blueprint $table) {
            $table->id();
            $table->foreignId('appointment_id')
                ->constrained('appointments')
                ->onDelete('cascade');
            $table->string('key', 100);
            $table->text('value')->nullable();

            // Composite unique constraint
            $table->unique(['appointment_id', 'key'], 'idx_appointment_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('appointment_metadata');
    }
};
```

---

## Low-Level Design: Eloquent Models

### HasUuid Trait

**File**: `app/Traits/HasUuid.php`

```php
<?php

namespace App\Traits;

use Illuminate\Support\Str;

trait HasUuid
{
    protected static function bootHasUuid(): void
    {
        static::creating(function ($model) {
            if (empty($model->uuid)) {
                $model->uuid = (string) Str::uuid();
            }
        });
    }
}
```

### Model: Customer

**File**: `app/Models/Customer.php`

```php
<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Customer extends Model
{
    use HasFactory, HasUuid, SoftDeletes;

    protected $fillable = [
        'first_name',
        'last_name',
        'email',
        'phone',
    ];

    protected $hidden = [
        'id',
    ];

    protected $casts = [
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    public function preferences(): HasMany
    {
        return $this->hasMany(CustomerPreference::class);
    }

    public function vehicles(): HasMany
    {
        return $this->hasMany(Vehicle::class);
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }

    public function getFullNameAttribute(): string
    {
        return "{$this->first_name} {$this->last_name}";
    }
}
```

### Model: CustomerPreference

**File**: `app/Models/CustomerPreference.php`

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerPreference extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'customer_id',
        'key',
        'value',
    ];

    protected $hidden = [
        'id',
        'customer_id',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
```

### Model: Vehicle

**File**: `app/Models/Vehicle.php`

```php
<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Vehicle extends Model
{
    use HasFactory, HasUuid, SoftDeletes;

    protected $fillable = [
        'customer_id',
        'vin',
        'make',
        'model',
        'year',
        'license_plate',
    ];

    protected $hidden = [
        'id',
        'customer_id',
    ];

    protected $casts = [
        'year' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function ($vehicle) {
            // Store VIN in uppercase
            if (!empty($vehicle->vin)) {
                $vehicle->vin = strtoupper($vehicle->vin);
            }
        });
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }
}
```

### Model: Dealership

**File**: `app/Models/Dealership.php`

```php
<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Dealership extends Model
{
    use HasFactory, HasUuid;

    protected $fillable = [
        'name',
        'address',
        'city',
        'phone',
        'timezone',
    ];

    protected $hidden = [
        'id',
    ];

    protected $casts = [
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function serviceBays(): HasMany
    {
        return $this->hasMany(ServiceBay::class);
    }

    public function technicians(): HasMany
    {
        return $this->hasMany(Technician::class);
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }
}
```

### Model: ServiceType

**File**: `app/Models/ServiceType.php`

```php
<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ServiceType extends Model
{
    use HasFactory, HasUuid;

    protected $fillable = [
        'name',
        'description',
        'estimated_duration_minutes',
    ];

    protected $hidden = [
        'id',
    ];

    protected $casts = [
        'estimated_duration_minutes' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function technicians(): BelongsToMany
    {
        return $this->belongsToMany(
            Technician::class,
            'technician_specializations'
        );
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }
}
```

### Model: ServiceBay

**File**: `app/Models/ServiceBay.php`

```php
<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ServiceBay extends Model
{
    use HasFactory, HasUuid;

    protected $fillable = [
        'dealership_id',
        'name',
        'bay_type',
        'status',
    ];

    protected $hidden = [
        'id',
        'dealership_id',
    ];

    protected $casts = [
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function dealership(): BelongsTo
    {
        return $this->belongsTo(Dealership::class);
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }
}
```

### Model: Technician

**File**: `app/Models/Technician.php`

```php
<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Technician extends Model
{
    use HasFactory, HasUuid;

    protected $fillable = [
        'dealership_id',
        'first_name',
        'last_name',
        'email',
        'status',
    ];

    protected $hidden = [
        'id',
        'dealership_id',
    ];

    protected $casts = [
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function dealership(): BelongsTo
    {
        return $this->belongsTo(Dealership::class);
    }

    public function specializations(): BelongsToMany
    {
        return $this->belongsToMany(
            ServiceType::class,
            'technician_specializations'
        );
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    public function getFullNameAttribute(): string
    {
        return "{$this->first_name} {$this->last_name}";
    }

    public function isQualifiedFor(int $serviceTypeId): bool
    {
        return $this->specializations()
            ->where('service_type_id', $serviceTypeId)
            ->exists();
    }
}
```

### Model: Appointment

**File**: `app/Models/Appointment.php`

```php
<?php

namespace App\Models;

use App\Enums\AppointmentStatus;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Appointment extends Model
{
    use HasFactory, HasUuid, SoftDeletes;

    protected $fillable = [
        'customer_id',
        'vehicle_id',
        'dealership_id',
        'service_type_id',
        'technician_id',
        'service_bay_id',
        'scheduled_start_at',
        'scheduled_end_at',
        'status',
        'notes',
    ];

    protected $hidden = [
        'id',
        'customer_id',
        'vehicle_id',
        'dealership_id',
        'service_type_id',
        'technician_id',
        'service_bay_id',
    ];

    protected $casts = [
        'scheduled_start_at' => 'datetime',
        'scheduled_end_at' => 'datetime',
        'status' => AppointmentStatus::class,
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function dealership(): BelongsTo
    {
        return $this->belongsTo(Dealership::class);
    }

    public function serviceType(): BelongsTo
    {
        return $this->belongsTo(ServiceType::class);
    }

    public function technician(): BelongsTo
    {
        return $this->belongsTo(Technician::class);
    }

    public function serviceBay(): BelongsTo
    {
        return $this->belongsTo(ServiceBay::class);
    }

    public function metadata(): HasMany
    {
        return $this->hasMany(AppointmentMetadata::class);
    }

    // Query scopes for filtering
    public function scopeForDealership($query, int $dealershipId)
    {
        return $query->where('dealership_id', $dealershipId);
    }

    public function scopeWithStatus($query, AppointmentStatus $status)
    {
        return $query->where('status', $status);
    }

    public function scopeInDateRange($query, $startDate, $endDate)
    {
        return $query->whereBetween('scheduled_start_at', [$startDate, $endDate]);
    }

    public function scopeNonTerminal($query)
    {
        return $query->whereIn('status', [
            AppointmentStatus::PENDING->value,
            AppointmentStatus::CONFIRMED->value,
            AppointmentStatus::IN_PROGRESS->value,
        ]);
    }
}
```

### Model: AppointmentMetadata

**File**: `app/Models/AppointmentMetadata.php`

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AppointmentMetadata extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'appointment_id',
        'key',
        'value',
    ];

    protected $hidden = [
        'id',
        'appointment_id',
    ];

    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }
}
```

---

## Low-Level Design: Enums

### AppointmentStatus Enum

**File**: `app/Enums/AppointmentStatus.php`

```php
<?php

namespace App\Enums;

enum AppointmentStatus: string
{
    case PENDING = 'pending';
    case CONFIRMED = 'confirmed';
    case IN_PROGRESS = 'in_progress';
    case COMPLETED = 'completed';
    case CANCELLED = 'cancelled';

    /**
     * Check if this status is terminal (cannot be modified)
     */
    public function isTerminal(): bool
    {
        return in_array($this, [
            self::COMPLETED,
            self::CANCELLED,
        ]);
    }

    /**
     * Check if this status blocks resource availability
     */
    public function blocksAvailability(): bool
    {
        return in_array($this, [
            self::PENDING,
            self::CONFIRMED,
            self::IN_PROGRESS,
        ]);
    }

    /**
     * Get human-readable label
     */
    public function label(): string
    {
        return match($this) {
            self::PENDING => 'Pending',
            self::CONFIRMED => 'Confirmed',
            self::IN_PROGRESS => 'In Progress',
            self::COMPLETED => 'Completed',
            self::CANCELLED => 'Cancelled',
        };
    }

    /**
     * Get all non-terminal statuses
     */
    public static function nonTerminal(): array
    {
        return [
            self::PENDING,
            self::CONFIRMED,
            self::IN_PROGRESS,
        ];
    }

    /**
     * Get all terminal statuses
     */
    public static function terminal(): array
    {
        return [
            self::COMPLETED,
            self::CANCELLED,
        ];
    }
}
```

---

## Low-Level Design: Database Seeders

### DatabaseSeeder (Main Orchestrator)

**File**: `database/seeders/DatabaseSeeder.php`

```php
<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            DealershipSeeder::class,
            ServiceTypeSeeder::class,
            ServiceBaySeeder::class,
            TechnicianSeeder::class,
            CustomerSeeder::class,
            VehicleSeeder::class,
        ]);
    }
}
```

### DealershipSeeder

**File**: `database/seeders/DealershipSeeder.php`

```php
<?php

namespace Database\Seeders;

use App\Models\Dealership;
use Illuminate\Database\Seeder;

class DealershipSeeder extends Seeder
{
    public function run(): void
    {
        $dealerships = [
            [
                'name' => 'Downtown Auto Service',
                'address' => '123 Main Street',
                'city' => 'New York',
                'phone' => '+1-212-555-0100',
                'timezone' => 'America/New_York',
            ],
            [
                'name' => 'Westside Motors',
                'address' => '456 Oak Avenue',
                'city' => 'Los Angeles',
                'phone' => '+1-310-555-0200',
                'timezone' => 'America/Los_Angeles',
            ],
        ];

        foreach ($dealerships as $dealership) {
            Dealership::create($dealership);
        }
    }
}
```

### ServiceTypeSeeder

**File**: `database/seeders/ServiceTypeSeeder.php`

```php
<?php

namespace Database\Seeders;

use App\Models\ServiceType;
use Illuminate\Database\Seeder;

class ServiceTypeSeeder extends Seeder
{
    public function run(): void
    {
        $serviceTypes = [
            [
                'name' => 'Oil Change',
                'description' => 'Standard oil and filter change',
                'estimated_duration_minutes' => 30,
            ],
            [
                'name' => 'Brake Service',
                'description' => 'Brake pad replacement and rotor resurfacing',
                'estimated_duration_minutes' => 90,
            ],
            [
                'name' => 'Tire Rotation',
                'description' => 'Rotate all four tires and check alignment',
                'estimated_duration_minutes' => 45,
            ],
            [
                'name' => 'Engine Diagnostic',
                'description' => 'Computer diagnostic scan and analysis',
                'estimated_duration_minutes' => 60,
            ],
            [
                'name' => 'Transmission Service',
                'description' => 'Transmission fluid change and inspection',
                'estimated_duration_minutes' => 120,
            ],
        ];

        foreach ($serviceTypes as $serviceType) {
            ServiceType::create($serviceType);
        }
    }
}
```

### ServiceBaySeeder

**File**: `database/seeders/ServiceBaySeeder.php`

```php
<?php

namespace Database\Seeders;

use App\Models\Dealership;
use App\Models\ServiceBay;
use Illuminate\Database\Seeder;

class ServiceBaySeeder extends Seeder
{
    public function run(): void
    {
        $dealerships = Dealership::all();

        foreach ($dealerships as $dealership) {
            // Create 5 service bays per dealership
            for ($i = 1; $i <= 5; $i++) {
                ServiceBay::create([
                    'dealership_id' => $dealership->id,
                    'name' => "Bay {$i}",
                    'bay_type' => $this->getBayType($i),
                    'status' => 'active',
                ]);
            }
        }
    }

    private function getBayType(int $bayNumber): string
    {
        return match($bayNumber) {
            1, 2, 3 => 'general',
            4 => 'electric',
            5 => 'bodywork',
            default => 'general',
        };
    }
}
```

### TechnicianSeeder

**File**: `database/seeders/TechnicianSeeder.php`

```php
<?php

namespace Database\Seeders;

use App\Models\Dealership;
use App\Models\ServiceType;
use App\Models\Technician;
use Illuminate\Database\Seeder;

class TechnicianSeeder extends Seeder
{
    public function run(): void
    {
        $dealerships = Dealership::all();
        $serviceTypes = ServiceType::all();

        $technicianNames = [
            ['John', 'Smith'],
            ['Sarah', 'Johnson'],
            ['Michael', 'Williams'],
            ['Emily', 'Brown'],
            ['David', 'Jones'],
        ];

        foreach ($dealerships as $dealership) {
            foreach ($technicianNames as $index => $name) {
                $technician = Technician::create([
                    'dealership_id' => $dealership->id,
                    'first_name' => $name[0],
                    'last_name' => $name[1],
                    'email' => strtolower($name[0] . '.' . $name[1]) .
                               '@' . str_replace(' ', '', strtolower($dealership->name)) . '.com',
                    'status' => 'active',
                ]);

                // Assign 2-3 random specializations per technician
                $specializationCount = rand(2, 3);
                $randomServiceTypes = $serviceTypes->random($specializationCount);

                foreach ($randomServiceTypes as $serviceType) {
                    $technician->specializations()->attach($serviceType->id);
                }
            }
        }
    }
}
```

### CustomerSeeder

**File**: `database/seeders/CustomerSeeder.php`

```php
<?php

namespace Database\Seeders;

use App\Models\Customer;
use Illuminate\Database\Seeder;

class CustomerSeeder extends Seeder
{
    public function run(): void
    {
        $customers = [
            [
                'first_name' => 'Alice',
                'last_name' => 'Anderson',
                'email' => 'alice.anderson@example.com',
                'phone' => '+1-555-0101',
            ],
            [
                'first_name' => 'Bob',
                'last_name' => 'Baker',
                'email' => 'bob.baker@example.com',
                'phone' => '+1-555-0102',
            ],
            [
                'first_name' => 'Carol',
                'last_name' => 'Carter',
                'email' => 'carol.carter@example.com',
                'phone' => '+1-555-0103',
            ],
            [
                'first_name' => 'Daniel',
                'last_name' => 'Davis',
                'email' => 'daniel.davis@example.com',
                'phone' => '+1-555-0104',
            ],
            [
                'first_name' => 'Emma',
                'last_name' => 'Evans',
                'email' => 'emma.evans@example.com',
                'phone' => '+1-555-0105',
            ],
        ];

        foreach ($customers as $customerData) {
            $customer = Customer::create($customerData);

            // Add sample preferences for some customers
            if (rand(0, 1)) {
                $customer->preferences()->create([
                    'key' => 'preferred_contact_method',
                    'value' => rand(0, 1) ? 'email' : 'phone',
                ]);
            }

            if (rand(0, 1)) {
                $customer->preferences()->create([
                    'key' => 'marketing_opt_in',
                    'value' => rand(0, 1) ? 'true' : 'false',
                ]);
            }
        }
    }
}
```

### VehicleSeeder

**File**: `database/seeders/VehicleSeeder.php`

```php
<?php

namespace Database\Seeders;

use App\Models\Customer;
use App\Models\Vehicle;
use Illuminate\Database\Seeder;

class VehicleSeeder extends Seeder
{
    public function run(): void
    {
        $customers = Customer::all();

        $vehicleTemplates = [
            ['make' => 'Honda', 'model' => 'Civic'],
            ['make' => 'Toyota', 'model' => 'Camry'],
            ['make' => 'Ford', 'model' => 'F-150'],
            ['make' => 'Tesla', 'model' => 'Model 3'],
            ['make' => 'Chevrolet', 'model' => 'Silverado'],
            ['make' => 'BMW', 'model' => '3 Series'],
            ['make' => 'Mercedes-Benz', 'model' => 'C-Class'],
            ['make' => 'Nissan', 'model' => 'Altima'],
        ];

        foreach ($customers as $customer) {
            // Each customer gets 2-3 vehicles
            $vehicleCount = rand(2, 3);

            for ($i = 0; $i < $vehicleCount; $i++) {
                $template = $vehicleTemplates[array_rand($vehicleTemplates)];

                Vehicle::create([
                    'customer_id' => $customer->id,
                    'vin' => $this->generateVin(),
                    'make' => $template['make'],
                    'model' => $template['model'],
                    'year' => rand(2015, 2024),
                    'license_plate' => $this->generateLicensePlate(),
                ]);
            }
        }
    }

    private function generateVin(): string
    {
        // Generate a valid 17-character VIN (excluding I, O, Q)
        $chars = 'ABCDEFGHJKLMNPRSTUVWXYZ0123456789';
        $vin = '';

        for ($i = 0; $i < 17; $i++) {
            $vin .= $chars[rand(0, strlen($chars) - 1)];
        }

        return $vin;
    }

    private function generateLicensePlate(): string
    {
        // Generate format: ABC1234
        $letters = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $plate = '';

        for ($i = 0; $i < 3; $i++) {
            $plate .= $letters[rand(0, 25)];
        }

        $plate .= rand(1000, 9999);

        return $plate;
    }
}
```

---

## Correctness Properties

### Database Integrity Properties

**Property 1: Referential Integrity**

```
∀ appointment ∈ appointments:
  ∃ customer ∈ customers: appointment.customer_id = customer.id ∧
  ∃ vehicle ∈ vehicles: appointment.vehicle_id = vehicle.id ∧
  ∃ dealership ∈ dealerships: appointment.dealership_id = dealership.id ∧
  ∃ service_type ∈ service_types: appointment.service_type_id = service_type.id ∧
  ∃ technician ∈ technicians: appointment.technician_id = technician.id ∧
  ∃ service_bay ∈ service_bays: appointment.service_bay_id = service_bay.id
```

**Enforcement**: Database-level FK constraints with `ON DELETE RESTRICT`

**Property 2: UUID Uniqueness**

```
∀ table ∈ {customers, vehicles, dealerships, service_types, service_bays, technicians, appointments}:
  ∀ row1, row2 ∈ table:
    row1 ≠ row2 ⟹ row1.uuid ≠ row2.uuid
```

**Enforcement**: UNIQUE constraint on uuid columns

**Property 3: VIN Uniqueness**

```
∀ vehicle1, vehicle2 ∈ vehicles:
  vehicle1 ≠ vehicle2 ⟹ vehicle1.vin ≠ vehicle2.vin
```

**Enforcement**: UNIQUE constraint on vehicles.vin column

**Property 4: Email Uniqueness (Customers)**

```
∀ customer1, customer2 ∈ customers WHERE deleted_at IS NULL:
  customer1 ≠ customer2 ⟹ customer1.email ≠ customer2.email
```

**Enforcement**: UNIQUE constraint on customers.email column

**Property 5: Technician Specialization Uniqueness**

```
∀ spec1, spec2 ∈ technician_specializations:
  spec1 ≠ spec2 ⟹
    (spec1.technician_id, spec1.service_type_id) ≠
    (spec2.technician_id, spec2.service_type_id)
```

**Enforcement**: Composite UNIQUE constraint on (technician_id, service_type_id)

**Property 6: EAV Key Uniqueness**

```
∀ pref1, pref2 ∈ customer_preferences:
  pref1 ≠ pref2 ⟹
    (pref1.customer_id, pref1.key) ≠ (pref2.customer_id, pref2.key)

∀ meta1, meta2 ∈ appointment_metadata:
  meta1 ≠ meta2 ⟹
    (meta1.appointment_id, meta1.key) ≠ (meta2.appointment_id, meta2.key)
```

**Enforcement**: Composite UNIQUE constraints on EAV tables

### Soft Delete Properties

**Property 7: Soft Delete Visibility**

```
∀ customer ∈ customers WHERE deleted_at IS NOT NULL:
  customer ∉ Customer::all()
```

**Enforcement**: Eloquent global scope filters deleted_at IS NULL

**Property 8: Cascade Delete on EAV**

```
∀ customer ∈ customers:
  customer.delete() ⟹
    ∀ pref ∈ customer_preferences WHERE pref.customer_id = customer.id:
      pref.deleted = true
```

**Enforcement**: FK constraint with ON DELETE CASCADE

### Data Validation Properties

**Property 9: VIN Format**

```
∀ vehicle ∈ vehicles:
  vehicle.vin matches /^[A-HJ-NPR-Z0-9]{17}$/ ∧
  vehicle.vin = uppercase(vehicle.vin)
```

**Enforcement**: Model boot method + FormRequest validation

**Property 10: Appointment Time Ordering**

```
∀ appointment ∈ appointments:
  appointment.scheduled_start_at < appointment.scheduled_end_at
```

**Enforcement**: Application-level validation in FormRequest

**Property 11: Status Enum Validity**

```
∀ appointment ∈ appointments:
  appointment.status ∈ {pending, confirmed, in_progress, completed, cancelled}
```

**Enforcement**: Database ENUM constraint + PHP enum casting

### Index Effectiveness Properties

**Property 12: Bay Overlap Query Uses Index**

```
EXPLAIN SELECT * FROM appointments
WHERE service_bay_id = ?
  AND scheduled_start_at < ?
  AND scheduled_end_at > ?
⟹ type = 'ref' ∧ key = 'idx_bay_window'
```

**Verification**: Run EXPLAIN query and assert index usage

**Property 13: Technician Overlap Query Uses Index**

```
EXPLAIN SELECT * FROM appointments
WHERE technician_id = ?
  AND scheduled_start_at < ?
  AND scheduled_end_at > ?
⟹ type = 'ref' ∧ key = 'idx_tech_window'
```

**Verification**: Run EXPLAIN query and assert index usage

**Property 14: Customer Appointment List Uses Index**

```
EXPLAIN SELECT * FROM appointments
WHERE customer_id = ?
  AND status = ?
⟹ type = 'ref' ∧ key = 'idx_customer_appt'
```

**Verification**: Run EXPLAIN query and assert index usage

---

## Summary

This design document establishes the complete database schema for EPIC 2 of the Keyloop Unified Service Scheduler. The schema supports resource-constrained appointment booking with the following key characteristics:

**10 Core Tables**:

1. customers (with soft delete)
2. customer_preferences (EAV)
3. vehicles (with soft delete)
4. dealerships
5. service_types
6. service_bays (status field)
7. technicians (status field)
8. technician_specializations (junction)
9. appointments (with soft delete, heavily indexed)
10. appointment_metadata (EAV)

**Key Design Decisions**:

- UUID columns on all API-exposed entities for external identification
- Soft deletes on customer-facing entities (customers, vehicles, appointments)
- Status fields on operational resources (dealerships, service_bays, technicians)
- EAV pattern for extensibility without schema changes
- 5 composite indexes on appointments table for overlap query performance
- Database-level FK constraints for referential integrity
- AppointmentStatus enum with terminal state checking

**Performance Optimizations**:

- Composite indexes ordered by selectivity (resource_id, start_time, end_time)
- Index on (dealership_id, status) for resource queries
- Index on (customer_id, status) for customer appointment lists
- Soft delete indexes for efficient filtering

**Extensibility**:

- EAV tables allow adding custom attributes without migrations
- Bay types are informational (no validation) for future flexibility
- Timezone stored on dealerships for future local time features
- Metadata tables support arbitrary key-value pairs

**Next Steps** (EPIC 3-9):

- Implement domain services (CustomerService, VehicleService, AvailabilityService, AppointmentService)
- Build REST API endpoints with FormRequest validation
- Implement overlap detection logic with pessimistic locking
- Add Redis caching layer with tag-based invalidation
- Create comprehensive test suite (unit + feature tests)
