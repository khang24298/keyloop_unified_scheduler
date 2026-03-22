<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Vehicle\StoreVehicleRequest;
use App\Http\Resources\VehicleResource;
use App\Services\Domain\Customer\CustomerService;
use App\Services\Domain\Vehicle\VehicleService;
use Illuminate\Http\JsonResponse;

class VehicleController extends Controller
{
    public function __construct(
        private CustomerService $customerService,
        private VehicleService $vehicleService,
    ) {}

    public function store(StoreVehicleRequest $request, string $uuid): JsonResponse
    {
        $customer = $this->customerService->findByUuid($uuid);
        $vehicle = $this->vehicleService->addToCustomer($customer, $request->validated());

        return (new VehicleResource($vehicle))
            ->response()
            ->setStatusCode(201);
    }

    public function index(string $uuid): JsonResponse
    {
        $user = request()->user();

        if ($user->isCustomer() && $user->customer?->uuid !== $uuid) {
            abort(403);
        }

        $customer = $this->customerService->findByUuid($uuid);
        $vehicles = $this->vehicleService->listForCustomer($customer);

        return VehicleResource::collection($vehicles)->response();
    }
}
