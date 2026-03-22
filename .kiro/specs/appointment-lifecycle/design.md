# Design Document: Appointment Lifecycle

## Overview

This design completes the appointment lifecycle management by implementing cancellation and rescheduling operations with comprehensive testing. The implementation builds on Epic 6 (Core Booking) and focuses on state transitions, authorization rules, cache invalidation, and atomic resource re-validation. Both cancel and reschedule operations already have controller and service implementations; this epic adds comprehensive feature tests to validate all business rules and edge cases.

## Architecture

### State Transition Diagram

```mermaid
stateDiagram-v2
    [*] --> pending: POST /appointments
    pending --> confirmed: PATCH /{uuid}/confirm
    pending --> cancelled: PATCH /{uuid}/cancel
    confirmed --> in_progress: (manual update)
    confirmed --> cancelled: PATCH /{uuid}/cancel
    confirmed --> confirmed: PATCH /{uuid}/reschedule
    in_progress --> completed: (manual update)
    in_progress --> cancelled: PATCH /{uuid}/cancel
    cancelled --> [*]
    completed --> [*]

    note right of cancelled: Terminal state
    note right of completed: Terminal state
```

### Sequence Diagram: Cancel Appointment

```mermaid
sequenceDiagram
    participant C as Customer/Advisor
    participant API as AppointmentController
    participant S as AppointmentService
    participant DB as Database
    participant Cache as Redis

    C->>API: PATCH /appointments/{uuid}/cancel
    API->>S: find(uuid)
    S->>DB: SELECT appointment
    DB-->>S: Appointment
    API->>API: authorize(user, appointment)
    API->>S: cancel(appointment, reason)
    S->>S: validate not terminal
    S->>DB: UPDATE status=cancelled, notes
    S->>Cache: invalidate dealership:{uuid}
    S-->>API: Updated Appointment
    API-->>C: 200 AppointmentResource
```
