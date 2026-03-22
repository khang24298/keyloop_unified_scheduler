# Implementation Plan: Database Schema & Migrations

## Overview

This plan implements EPIC 2 from the product backlog: complete database schema for the Keyloop Unified Service Scheduler. The implementation creates 10 database tables with proper foreign key constraints, performance indexes, and extensibility patterns (EAV tables). All customer-facing entities use soft deletes, while operational resources use status fields.

The design supports resource-constrained appointment booking where customers book service appointments for vehicles at dealerships, with real-time availability checks for both service bays and qualified technicians.

## Implementation Language

**PHP 8.3+ with Laravel 13.x** (as specified in the design document)

## Tasks

- [x]   1. Story 2.1 — Core Reference Tables (dealerships, service_types)
    - [x] 1.1 Create HasUuid trait for automatic UUID generation
        - Create `app/Traits/HasUuid.php` with boot method
        - Auto-generate UUID on model creation if empty
        - _Requirements: 2.1.1, 2.1.2_

    - [x] 1.2 Create dealerships migration
        - Create migration `2026_03_22_100004_create_dealerships_table.php`
        - Add columns: id, uuid (UNIQUE), name, address, city, phone, timezone (DEFAULT UTC), timestamps
        - Add index on uuid
        - _Requirements: 2.1.1_

    - [x] 1.3 Create Dealership model with relationships
        - Create `app/Models/Dealership.php` with HasUuid trait
        - Define fillable fields (name, address, city, phone, timezone)
        - Add relationships: hasMany serviceBays, technicians, appointments
        - Hide integer id from API responses
        - _Requirements: 2.1.1_

    - [x] 1.4 Create service_types migration
        - Create migration `2026_03_22_100005_create_service_types_table.php`
        - Add columns: id, uuid (UNIQUE), name, description, estimated_duration_minutes (SMALLINT UNSIGNED), timestamps
        - Add index on uuid
        - _Requirements: 2.1.2_

    - [x] 1.5 Create ServiceType model with relationships
        - Create `app/Models/ServiceType.php` with HasUuid trait
        - Define fillable fields (name, description, estimated_duration_minutes)
        - Add relationships: belongsToMany technicians (via technician_specializations), hasMany appointments
        - Cast estimated_duration_minutes to integer
        - Hide integer id from API responses
        - _Requirements: 2.1.2_

    - [x] 1.6 Write unit tests for core reference models
        - Test UUID auto-generation on Dealership and ServiceType creation
        - Test HasUuid trait generates valid UUID format
        - Test model relationships return correct types
        - _Requirements: 2.1.1, 2.1.2_

- [x]   2. Story 2.2 — Customer & Preferences Tables
    - [x] 2.1 Create customers migration
        - Create migration `2026_03_22_100001_create_customers_table.php`
        - Add columns: id, uuid (UNIQUE), first_name, last_name, email (UNIQUE), phone, timestamps, soft delete
        - Add indexes on uuid, email, deleted_at
        - _Requirements: 2.2.1_

    - [x] 2.2 Create Customer model with soft deletes
        - Create `app/Models/Customer.php` with HasUuid and SoftDeletes traits
        - Define fillable fields (first_name, last_name, email, phone)
        - Add relationships: hasMany preferences, vehicles, appointments
        - Add getFullNameAttribute accessor
        - Hide integer id from API responses
        - _Requirements: 2.2.1_

    - [x] 2.3 Create customer_preferences migration (EAV pattern)
        - Create migration `2026_03_22_100002_create_customer_preferences_table.php`
        - Add columns: id, customer_id (FK CASCADE), key, value (TEXT nullable)
        - Add composite unique constraint on (customer_id, key)
        - _Requirements: 2.2.2_

    - [x] 2.4 Create CustomerPreference model
        - Create `app/Models/CustomerPreference.php` without timestamps
        - Define fillable fields (customer_id, key, value)
        - Add relationship: belongsTo customer
        - Hide id and customer_id from API responses
        - _Requirements: 2.2.2_

    - [x] 2.5 Write unit tests for customer domain
        - Test Customer soft delete behavior (deleted_at set, not physically deleted)
        - Test Customer soft delete cascades to preferences
        - Test CustomerPreference composite unique constraint
        - Test Customer relationships (preferences, vehicles, appointments)
        - Test full_name accessor returns "first_name last_name"
        - _Requirements: 2.2.1, 2.2.2_

- [x]   3. Story 2.3 — Vehicles Table
    - [x] 3.1 Create vehicles migration
        - Create migration `2026_03_22_100003_create_vehicles_table.php`
        - Add columns: id, uuid (UNIQUE), customer_id (FK CASCADE), vin (UNIQUE 17 chars), make, model, year (SMALLINT), license_plate (nullable), timestamps, soft delete
        - Add indexes on uuid, vin, customer_id, deleted_at
        - _Requirements: 2.3.1_

    - [x] 3.2 Create Vehicle model with VIN normalization
        - Create `app/Models/Vehicle.php` with HasUuid and SoftDeletes traits
        - Define fillable fields (customer_id, vin, make, model, year, license_plate)
        - Add booted() method to store VIN in uppercase on creation
        - Add relationships: belongsTo customer, hasMany appointments
        - Cast year to integer
        - Hide id and customer_id from API responses
        - _Requirements: 2.3.1_

    - [x] 3.3 Write unit tests for vehicle domain
        - Test Vehicle belongs to Customer relationship
        - Test Customer has many Vehicles relationship
        - Test VIN stored in uppercase (input "abc123..." becomes "ABC123...")
        - Test VIN unique constraint (duplicate VIN throws exception)
        - Test Vehicle soft delete behavior
        - Test FK cascade (deleting customer cascades to vehicles)
        - _Requirements: 2.3.1_

- [x]   4. Story 2.4 — Service Bays & Technicians Tables
    - [x] 4.1 Create service_bays migration
        - Create migration `2026_03_22_100006_create_service_bays_table.php`
        - Add columns: id, uuid (UNIQUE), dealership_id (FK CASCADE), name, bay_type (VARCHAR 50 nullable), status ENUM(active, maintenance, inactive) DEFAULT active, timestamps
        - Add indexes on uuid and composite (dealership_id, status)
        - _Requirements: 2.4.1_

    - [x] 4.2 Create ServiceBay model with status scope
        - Create `app/Models/ServiceBay.php` with HasUuid trait (NO soft deletes)
        - Define fillable fields (dealership_id, name, bay_type, status)
        - Add relationships: belongsTo dealership, hasMany appointments
        - Add scopeActive query scope (WHERE status = 'active')
        - Hide id and dealership_id from API responses
        - _Requirements: 2.4.1_

    - [x] 4.3 Create technicians migration
        - Create migration `2026_03_22_100007_create_technicians_table.php`
        - Add columns: id, uuid (UNIQUE), dealership_id (FK CASCADE), first_name, last_name, email (UNIQUE nullable), status ENUM(active, on_leave, inactive) DEFAULT active, timestamps
        - Add indexes on uuid, composite (dealership_id, status), and email
        - _Requirements: 2.4.2_

    - [x] 4.4 Create Technician model with qualification check
        - Create `app/Models/Technician.php` with HasUuid trait (NO soft deletes)
        - Define fillable fields (dealership_id, first_name, last_name, email, status)
        - Add relationships: belongsTo dealership, belongsToMany specializations (via technician_specializations), hasMany appointments
        - Add scopeActive query scope (WHERE status = 'active')
        - Add getFullNameAttribute accessor
        - Add isQualifiedFor(int $serviceTypeId) method
        - Hide id and dealership_id from API responses
        - _Requirements: 2.4.2_

    - [x] 4.5 Create technician_specializations migration (junction table)
        - Create migration `2026_03_22_100008_create_technician_specializations_table.php`
        - Add columns: id, technician_id (FK CASCADE), service_type_id (FK CASCADE)
        - Add composite unique constraint on (technician_id, service_type_id)
        - Add index on service_type_id
        - _Requirements: 2.4.3_

    - [x] 4.6 Write unit tests for resource domain
        - Test ServiceBay belongs to Dealership relationship
        - Test Technician belongs to Dealership relationship
        - Test Technician has many Specializations (belongsToMany)
        - Test composite index exists on (dealership_id, status) for both tables
        - Test technician_specializations unique constraint prevents duplicates
        - Test deleting dealership cascades to service bays and technicians
        - Test scopeActive filters by status='active'
        - Test Technician isQualifiedFor() method
        - _Requirements: 2.4.1, 2.4.2, 2.4.3_

- [x]   5. Story 2.5 — Appointments Table
    - [x] 5.1 Create appointments migration with performance indexes
        - Create migration `2026_03_22_100009_create_appointments_table.php`
        - Add columns: id, uuid (UNIQUE), customer_id, vehicle_id, dealership_id, service_type_id, technician_id, service_bay_id (all FK RESTRICT), scheduled_start_at, scheduled_end_at (DATETIME), status ENUM (5 values) DEFAULT confirmed, notes (TEXT nullable), timestamps, soft delete
        - Add 5 critical performance indexes: idx_uuid, idx_bay_window (service_bay_id, scheduled_start_at, scheduled_end_at), idx_tech_window (technician_id, scheduled_start_at, scheduled_end_at), idx_dealer_date (dealership_id, scheduled_start_at, status), idx_customer_appt (customer_id, status)
        - _Requirements: 2.5.1_

    - [x] 5.2 Create Appointment model with enum casting
        - Create `app/Models/Appointment.php` with HasUuid and SoftDeletes traits
        - Define fillable fields (all FK fields, scheduled_start_at, scheduled_end_at, status, notes)
        - Cast status to AppointmentStatus enum, datetime fields to datetime
        - Add relationships: belongsTo customer, vehicle, dealership, serviceType, technician, serviceBay; hasMany metadata
        - Add query scopes: scopeForDealership, scopeWithStatus, scopeInDateRange, scopeNonTerminal
        - Hide all integer FK fields from API responses
        - _Requirements: 2.5.1_

    - [x] 5.3 Create appointment_metadata migration (EAV pattern)
        - Create migration `2026_03_22_100010_create_appointment_metadata_table.php`
        - Add columns: id, appointment_id (FK CASCADE), key, value (TEXT nullable)
        - Add composite unique constraint on (appointment_id, key)
        - _Requirements: 2.5.2_

    - [x] 5.4 Create AppointmentMetadata model
        - Create `app/Models/AppointmentMetadata.php` without timestamps
        - Define fillable fields (appointment_id, key, value)
        - Add relationship: belongsTo appointment
        - Hide id and appointment_id from API responses
        - _Requirements: 2.5.2_

    - [x] 5.5 Write unit tests for appointments domain
        - Test all 6 Appointment belongsTo relationships work correctly
        - Test Appointment hasMany metadata relationship
        - Test AppointmentStatus enum casting on status field
        - Test AppointmentStatus::CANCELLED->isTerminal() returns true
        - Test AppointmentStatus::CONFIRMED->isTerminal() returns false
        - Test AppointmentStatus::blocksAvailability() for non-terminal statuses
        - Test query scopes (scopeForDealership, scopeWithStatus, scopeInDateRange, scopeNonTerminal)
        - Test Appointment soft delete behavior
        - Test FK RESTRICT prevents deletion of referenced records
        - _Requirements: 2.5.1, 2.5.2_

    - [x] 5.6 Write integration tests for appointment indexes
        - Test idx_bay_window index exists with 3 columns
        - Test idx_tech_window index exists with 3 columns
        - Test idx_dealer_date index exists with 3 columns
        - Test idx_customer_appt index exists with 2 columns
        - Test overlap query performance using idx_bay_window
        - Test overlap query performance using idx_tech_window
        - _Requirements: 2.5.1_

- [x]   6. Story 2.6 — Database Seeders
    - [x] 6.1 Create DealershipSeeder
        - Create `database/seeders/DealershipSeeder.php`
        - Seed 2 dealerships: "Downtown Auto Service" (New York, America/New_York) and "Westside Motors" (Los Angeles, America/Los_Angeles)
        - Include address, city, phone, timezone for each
        - _Requirements: 2.6.1_

    - [x] 6.2 Create ServiceTypeSeeder
        - Create `database/seeders/ServiceTypeSeeder.php`
        - Seed 5 service types: Oil Change (30min), Brake Service (90min), Tire Rotation (45min), Engine Diagnostic (60min), Transmission Service (120min)
        - Include name, description, estimated_duration_minutes for each
        - _Requirements: 2.6.2_

    - [x] 6.3 Create ServiceBaySeeder
        - Create `database/seeders/ServiceBaySeeder.php`
        - Create 5 service bays per dealership (10 total)
        - Name bays "Bay 1" through "Bay 5"
        - Assign bay_type: bays 1-3 = "general", bay 4 = "electric", bay 5 = "bodywork"
        - All bays status = "active"
        - _Requirements: 2.6.3_

    - [x] 6.4 Create TechnicianSeeder with specializations
        - Create `database/seeders/TechnicianSeeder.php`
        - Create 5 technicians per dealership (10 total)
        - Use names: John Smith, Sarah Johnson, Michael Williams, Emily Brown, David Jones
        - Generate email from name + dealership name
        - Assign 2-3 random specializations per technician
        - All technicians status = "active"
        - _Requirements: 2.6.4_

    - [x] 6.5 Create CustomerSeeder with preferences
        - Create `database/seeders/CustomerSeeder.php`
        - Seed 5 customers: Alice Anderson, Bob Baker, Carol Carter, Daniel Davis, Emma Evans
        - Include email and phone for each
        - Randomly add preferences (preferred_contact_method, marketing_opt_in) for some customers
        - _Requirements: 2.6.5_

    - [x] 6.6 Create VehicleSeeder
        - Create `database/seeders/VehicleSeeder.php`
        - Create 2-3 vehicles per customer (10-15 total)
        - Use realistic VIN format (17 alphanumeric characters)
        - Include make, model, year, license_plate (optional)
        - Distribute vehicles across different makes (Honda, Toyota, Ford, BMW, Tesla)
        - _Requirements: 2.6.6_

    - [x] 6.7 Update DatabaseSeeder to orchestrate all seeders
        - Update `database/seeders/DatabaseSeeder.php`
        - Call seeders in correct order: Dealership, ServiceType, ServiceBay, Technician, Customer, Vehicle
        - Remove or preserve existing User seeder calls
        - _Requirements: 2.6.1, 2.6.2, 2.6.3, 2.6.4, 2.6.5, 2.6.6_

    - [x] 6.8 Write integration tests for seeders
        - Test `php artisan migrate:fresh --seed` completes without error
        - Assert seeded counts: Dealership::count() = 2, ServiceType::count() = 5, ServiceBay::count() = 10, Technician::count() = 10, Customer::count() = 5
        - Assert at least one technician qualified for every service type
        - Assert service bays spread across both dealerships
        - Assert vehicles belong to customers
        - _Requirements: 2.6.1, 2.6.2, 2.6.3, 2.6.4, 2.6.5, 2.6.6_

- [x]   7. Checkpoint — Verify schema and run tests
    - Run `make migrate-fresh` to verify all migrations execute cleanly
    - Run `make test` to ensure all unit and integration tests pass
    - Verify database structure matches design document
    - Ensure all tests pass, ask the user if questions arise

## Notes

- Tasks marked with `*` are optional testing tasks and can be skipped for faster MVP
- AppointmentStatus enum already exists at `app/Enums/AppointmentStatus.php` (DO NOT recreate)
- User model already has UUID support via booted() method (HasUuid trait will standardize this)
- All migrations use Laravel Schema Builder (Blueprint) for database-agnostic DDL
- Foreign key constraints defined at database level for referential integrity
- Composite indexes ordered by selectivity (resource_id first, then time range)
- EAV tables (customer_preferences, appointment_metadata) provide extensibility without schema changes
- Soft deletes on customer-facing entities (customers, vehicles, appointments)
- Status fields on operational resources (dealerships, service_types, service_bays, technicians)
- All models hide integer `id` from API responses, expose only `uuid`
- Seeders create realistic test data for end-to-end testing
- Each task references specific requirements for traceability
