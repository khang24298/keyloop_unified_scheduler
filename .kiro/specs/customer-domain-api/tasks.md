# Tasks: Customer Domain API (Epic 3)

## Task 1: CustomerResource — API response transformer
- [x] Create `app/Http/Resources/CustomerResource.php`
- Exposes: uuid, first_name, last_name, email, phone, created_at, updated_at
- Hides internal `id`

## Task 2: StoreCustomerRequest — registration validation
- [x] Create `app/Http/Requests/Customer/StoreCustomerRequest.php`
- Rules: first_name (required, string, max:100), last_name (required, string, max:100), email (required, email, unique:customers, max:255), phone (required, string, max:30)
- `authorize()` returns `true` (public endpoint)

## Task 3: UpdateCustomerRequest — update validation + authorization
- [x] Create `app/Http/Requests/Customer/UpdateCustomerRequest.php`
- Rules: first_name (sometimes, string, max:100), last_name (sometimes, string, max:100), phone (sometimes, string, max:30)
- `authorize()`: service_advisor → true; customer → only own UUID

## Task 4: CustomerController — thin HTTP layer
- [x] Implement `app/Http/Controllers/Api/V1/CustomerController.php`
- `store(StoreCustomerRequest)` → 201 CustomerResource
- `show(string $uuid)` → 200 CustomerResource (with 403 for unauthorized customer)
- `update(UpdateCustomerRequest, string $uuid)` → 200 CustomerResource

## Task 5: CustomerFactory — test data generation
- [x] Create `database/factories/CustomerFactory.php`

## Task 6: Fix routes — POST /customers is public
- [x] Move `POST /customers` outside auth:sanctum group in `routes/api.php`

## Task 7: Feature tests — API endpoints
- [x] Create `tests/Feature/Customer/CustomerApiTest.php`
- POST: valid → 201, missing email → 422, duplicate email → 422, no id in response
- GET: own profile → 200, other profile as customer → 403, non-existent → 404
- PATCH: valid update → 200, email ignored, other customer → 403

## Task 8: Unit tests — CustomerService
- [x] Create `tests/Unit/Services/CustomerServiceTest.php`
- register() creates DB record with UUID
- findByUuid() hits cache on second call
- update() invalidates cache
