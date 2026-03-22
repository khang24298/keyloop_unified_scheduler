<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Availability\GetServiceBaysRequest;
use App\Http\Requests\Availability\GetSlotsRequest;
use App\Http\Requests\Availability\GetTechniciansRequest;
use App\Http\Resources\ServiceBayAvailabilityResource;
use App\Http\Resources\TechnicianAvailabilityResource;
use App\Services\Domain\Scheduling\AvailabilityService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;

class AvailabilityController extends Controller
{
    public function __construct(
        private readonly AvailabilityService $availabilityService
    ) {}

    public function slots(GetSlotsRequest $request): JsonResponse
    {
        try {
            $validated = $request->validated();

            $slots = $this->availabilityService->getSlots(
                $validated['dealership_uuid'],
                $validated['service_type_uuid'],
                $validated['date']
            );

            return response()->json([
                'data' => $slots,
                'meta' => [
                    'dealership_uuid' => $validated['dealership_uuid'],
                    'service_type_uuid' => $validated['service_type_uuid'],
                    'date' => $validated['date'],
                    'cached' => true,
                    'ttl_seconds' => 60,
                ],
            ]);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'type' => 'https://tools.ietf.org/html/rfc7231#section-6.5.4',
                'title' => 'Not Found',
                'status' => 404,
                'detail' => 'Service type not found.',
            ], 404);
        }
    }

    public function technicians(GetTechniciansRequest $request): JsonResponse
    {
        try {
            $validated = $request->validated();

            $technicians = $this->availabilityService->getAvailableTechnicians(
                $validated['dealership_uuid'],
                $validated['service_type_uuid'],
                Carbon::parse($validated['start_at']),
                Carbon::parse($validated['end_at'])
            );

            return response()->json([
                'data' => TechnicianAvailabilityResource::collection($technicians),
                'meta' => [
                    'dealership_uuid' => $validated['dealership_uuid'],
                    'service_type_uuid' => $validated['service_type_uuid'],
                    'start_at' => $validated['start_at'],
                    'end_at' => $validated['end_at'],
                    'count' => $technicians->count(),
                ],
            ]);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'type' => 'https://tools.ietf.org/html/rfc7231#section-6.5.4',
                'title' => 'Not Found',
                'status' => 404,
                'detail' => 'Dealership or service type not found.',
            ], 404);
        }
    }

    public function serviceBays(GetServiceBaysRequest $request): JsonResponse
    {
        try {
            $validated = $request->validated();

            $serviceBays = $this->availabilityService->getAvailableBays(
                $validated['dealership_uuid'],
                Carbon::parse($validated['start_at']),
                Carbon::parse($validated['end_at'])
            );

            return response()->json([
                'data' => ServiceBayAvailabilityResource::collection($serviceBays),
                'meta' => [
                    'dealership_uuid' => $validated['dealership_uuid'],
                    'start_at' => $validated['start_at'],
                    'end_at' => $validated['end_at'],
                    'count' => $serviceBays->count(),
                ],
            ]);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'type' => 'https://tools.ietf.org/html/rfc7231#section-6.5.4',
                'title' => 'Not Found',
                'status' => 404,
                'detail' => 'Dealership not found.',
            ], 404);
        }
    }
}
