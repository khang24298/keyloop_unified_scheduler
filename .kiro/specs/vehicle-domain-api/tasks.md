# Tasks: Vehicle Domain API (Epic 4)

## Task 1: VehicleFactory — test data generation
- [x] Create `database/factories/VehicleFactory.php`
- Generate valid 17-char VIN: uppercase alphanumeric, no I/O/Q (e.g. `strtoupper(fake()->regexify('[A-HJ-NPR-Z0-9]{17}'))`)
- Fields: uuid, customer_id (via `for(Customer::class)`), vin, make, model, year (1990–2025), license_plate (nullable)

## Task 2: StoreVehicleRequest — validation + authorization
- [x] Create `app/Http/Requests/Vehicle/StoreVehicleRequest.php`
- Rules:
  - `vin`: required, string, regex `/^[A-HJ-NPR-Z0-9]{17}$/i`, unique:vehicles,vin
  - `make`: required, string, max:100
  - `model`: required, string, max:100
  - `year`: required, integer, min:1900, max: current year + 1
  - `license_plate`: nullable, string, max:20
- `authorize()`: service_advisor → true; customer → only if `route('uuid') === user()->uuid`

## Task 3: VehicleResource — API response transformer
- [x] Create `app/Http/Resources/VehicleResource.php`
- Exposes: uuid, vin, make, model, year, license_plate, created_at (ISO 8601)
- Hides: id, customer_id

## Task 4: Extend VehicleService — add findByUuid and remove
- [x] Add `findByUuid(string $uuid): Vehicle` to `app/Services/Domain/Vehicle/VehicleService.php`
  - `Vehicle::where('uuid', $uuid)->firstOrFail()`
- [x] Add `remove(Vehicle $vehicle): void`
  - `$vehicle->delete()` (soft delete)

## Task 5: VehicleController — implement endpoints
- [x] Implement `app/Http/Controllers/Api/V1/VehicleController.php`
- Constructor: inject `CustomerService` and `VehicleService`
- `store(StoreVehicleRequest $request, string $uuid): JsonResponse`
  - Resolve customer via `CustomerService::findByUuid($uuid)` (404 if not found)
  - Call `VehicleService::addToCustomer($customer, $request->validated())`
  - Return `VehicleResource` with 201
- `index(string $uuid): JsonResponse`
  - Ownership check: customer role → abort 403 if `$uuid !== user()->uuid`
  - Resolve customer, call `VehicleService::listForCustomer($customer)`
  - Return `VehicleResource::collection(...)` with 200

## Task 6: Feature tests — VehicleApiTest
- [x] Create `tests/Feature/Vehicle/VehicleApiTest.php`
- POST `/customers/{uuid}/vehicles`:
  - Valid payload → 201, correct resource shape
  - VIN stored uppercase → assert `vin` in response is uppercase
  - Duplicate VIN → 422 with `vin` validation error
  - Invalid VIN (wrong length / bad chars) → 422
  - Year out of range → 422
  - Customer adds to another customer's account → 403
  - Service advisor adds to any customer → 201
  - Soft-deleted customer → 404
  - `id` and `customer_id` absent from response
- GET `/customers/{uuid}/vehicles`:
  - Customer lists own vehicles → 200, array
  - Customer lists another customer's vehicles → 403
  - Service advisor lists any customer's vehicles → 200
  - Soft-deleted customer → 404
