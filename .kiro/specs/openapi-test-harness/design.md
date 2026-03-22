# Design — Epic 8: OpenAPI Documentation & Test Harness

## Context

All API endpoints are implemented and routes are registered. The OpenAPI spec at
`docs/openapi.yaml` is missing 3 endpoints. Swagger UI is already served via Docker
at port 8080 using a volume mount of `./docs`. No code changes are needed — only
spec additions and a shell script.

## Story 8.1 — Complete OpenAPI 3.1 Specification

### Missing Endpoints

Three paths need to be appended to `docs/openapi.yaml`:

#### 1. `PATCH /appointments/{uuid}/confirm`

- **Auth**: BearerAuth required
- **Roles**: `service_advisor` or `technician` (own assigned appointments)
- **Request body**: none
- **Responses**:
  - `200` — AppointmentResource (status: confirmed)
  - `403` — customer role or technician not assigned
  - `404` — appointment not found
  - `422` — appointment not in `pending` state

#### 2. `GET /appointments/pending`

- **Auth**: BearerAuth required
- **Roles**: `service_advisor` (all pending), `technician` (own assigned pending)
- **Query params**: `dealership_uuid` (required), `cursor`, `per_page`
- **Responses**:
  - `200` — paginated list of AppointmentResource (status: pending)
  - `403` — customer role

#### 3. `POST /technicians`

- **Auth**: BearerAuth required
- **Roles**: `service_advisor` only
- **Request body**: `name`, `email`, `password`, `dealership_uuid`, `specialization_uuids[]`
- **Responses**:
  - `201` — TechnicianResource
  - `403` — non-service_advisor role
  - `422` — validation errors (duplicate email, invalid specialization UUIDs)

### Approach

Append path blocks to the existing `paths:` section in `docs/openapi.yaml`.
Reuse existing `$ref` component schemas where possible (`AppointmentResource`,
`ProblemDetails`, `BearerAuth`).

## Story 8.2 — End-to-End cURL Test Script

### File: `test_e2e.sh`

**Dependencies**: `curl`, `jq` (both available in the Docker app container)

**Happy path flow**:

```
POST /customers          → customer_uuid, login credentials stored
POST /login              → bearer_token
POST /customers/{uuid}/vehicles → vehicle_uuid
GET  /availability/slots?dealership_uuid=...&service_type_uuid=...&date=... → slot datetime
GET  /availability/technicians?... → technician_uuid
GET  /availability/service-bays?... → service_bay_uuid
POST /appointments       → appointment_uuid
PATCH /appointments/{uuid}/cancel → 200
```

**Script design**:
- `BASE_URL` defaults to `http://localhost:8000/api/v1`
- Uses seeded dealership/service-type UUIDs (from `DatabaseSeeder`)
- `assert_status <expected> <actual> <step_name>` helper function
- `extract <json> <jq_path>` helper using `jq -r`
- `set -euo pipefail` for fail-fast
- Exit code 0 on full success, 1 on any failure
- Colored output: `\033[32m✓\033[0m` green pass, `\033[31m✗\033[0m` red fail

### README Addition

Under a new `## Quick Smoke Test` section:
```bash
make up && make migrate-fresh
bash test_e2e.sh
```
