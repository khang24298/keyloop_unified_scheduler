<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Customer\StoreCustomerRequest;
use App\Http\Requests\Customer\UpdateCustomerRequest;
use App\Http\Resources\CustomerResource;
use App\Services\Domain\Customer\CustomerService;
use Illuminate\Http\JsonResponse;

class CustomerController extends Controller
{
    public function __construct(private CustomerService $service) {}

    public function store(StoreCustomerRequest $request): JsonResponse
    {
        $customer = $this->service->register($request->validated());

        return (new CustomerResource($customer))
            ->response()
            ->setStatusCode(201);
    }

    public function show(string $uuid): JsonResponse
    {
        $user = request()->user();

        // Customers can only view their own profile
        if ($user->isCustomer() && $user->customer?->uuid !== $uuid) {
            abort(403);
        }

        $customer = $this->service->findByUuid($uuid);

        return (new CustomerResource($customer))->response();
    }

    public function update(UpdateCustomerRequest $request, string $uuid): JsonResponse
    {
        $customer = $this->service->findByUuid($uuid);
        $customer = $this->service->update($customer, $request->validated());

        return (new CustomerResource($customer))->response();
    }
}
