# Product Overview

Keyloop Unified Service Scheduler — a RESTful backend for automotive dealership appointment booking with resource-constrained scheduling.

## Core Functionality

Customers book service appointments for vehicles at dealerships. The system enforces real-time availability checks for both service bays and qualified technicians before confirming appointments.

## Key Business Rules

- Service bay and qualified technician must both be free for the full appointment duration
- Technician qualification determined by `technician_specializations` matching the service type
- All appointments scoped per dealership
- Datetimes stored in UTC; timezone conversion is client responsibility
- Three user roles: `customer` (own appointments only), `service_advisor` (all appointments), `technician` (assigned appointments only)
- Appointments start as `pending` and require confirmation by service advisor or assigned technician

## Domain Model

- **Customer Domain**: Customer registration, profile management, vehicle registration
- **Scheduling Domain**: Appointment booking, cancellation, rescheduling, availability queries
- **Resource Domain**: Dealerships, service types, service bays, technicians with specializations

## API Design Principles

- RESTful JSON API at `/api/v1/`
- UUID-based external identifiers (never expose integer PKs)
- RFC 7807 Problem Details for all errors
- Cursor-based pagination on list endpoints
- Bearer token authentication via Laravel Sanctum
