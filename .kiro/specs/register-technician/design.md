# Story 3.5 — Register Technician

## Endpoint

`POST /api/v1/technicians`

## Authorization

- `service_advisor` role only (via `role:service_advisor` middleware)

## Request Body

```json
{
  "dealership_uuid": "uuid",
  "first_name": "string (max:100)",
  "last_name": "string (max:100)",
  "email": "string|email|unique:technicians",
  "specialization_uuids": ["uuid", ...],
  "status": "active|on_leave|inactive (default: active)"
}
```

- `specialization_uuids` — array of `ServiceType` UUIDs; each must exist
- `email` — optional, unique across technicians

## Response

`201 Created` — `TechnicianResource`

```json
{
  "uuid": "...",
  "first_name": "...",
  "last_name": "...",
  "full_name": "...",
  "email": "...",
  "status": "active",
  "dealership": { "uuid": "...", "name": "..." },
  "specializations": [{ "uuid": "...", "name": "..." }],
  "created_at": "ISO8601"
}
```

## Error Responses

- `401` — unauthenticated
- `403` — not service_advisor
- `422` — validation failure (duplicate email, unknown dealership/service_type UUID)

## Implementation Notes

- Resolve `dealership_uuid` → `dealership_id` FK in service
- Resolve `specialization_uuids` → `service_type_id` array, attach via pivot
- No soft deletes on technicians
