<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Appointment\CancelAppointmentRequest;
use App\Http\Requests\Appointment\ListAppointmentsRequest;
use App\Http\Requests\Appointment\RescheduleAppointmentRequest;
use App\Http\Requests\Appointment\StoreAppointmentRequest;
use App\Http\Resources\AppointmentResource;
use App\Models\Customer;
use App\Models\Vehicle;
use App\Services\Domain\Scheduling\AppointmentService;
use Illuminate\Http\JsonResponse;

class AppointmentController extends Controller
{
    public function __construct(private AppointmentService $service) {}

    public function store(StoreAppointmentRequest $request): JsonResponse
    {
        $customer = Customer::where('uuid', $request->customer_uuid)->firstOrFail();
        $vehicle = Vehicle::where('uuid', $request->vehicle_uuid)->firstOrFail();

        if ($vehicle->customer_id !== $customer->id) {
            abort(422, 'Vehicle does not belong to this customer.');
        }

        $appointment = $this->service->book($request->validated());

        return (new AppointmentResource($appointment))
            ->response()
            ->setStatusCode(201);
    }

    public function show(string $uuid): JsonResponse
    {
        $appointment = $this->service->find($uuid);
        $this->authorize('view', $appointment);

        return (new AppointmentResource($appointment))->response();
    }

    public function index(ListAppointmentsRequest $request): JsonResponse
    {
        $user = $request->user();
        $customerUuid = $user->isCustomer() ? $user->customer?->uuid : $request->customer_uuid;
        $technicianId = $user->isTechnician() ? $user->technician?->id : null;
        $perPage = min($request->per_page ?? 20, 100);
        $filters = array_merge($request->only(['status', 'from', 'to']), ['per_page' => $perPage]);

        $paginator = $this->service->listForCustomer($customerUuid, $technicianId, $filters);

        return response()->json([
            'data' => AppointmentResource::collection($paginator->items()),
            'meta' => [
                'next_cursor' => $paginator->nextCursor()?->encode(),
                'prev_cursor' => $paginator->previousCursor()?->encode(),
            ],
        ]);
    }

    public function pending(ListAppointmentsRequest $request): JsonResponse
    {
        $user = $request->user();

        if ($user->isCustomer()) {
            abort(403);
        }

        $technicianId = $user->isTechnician() ? $user->technician?->id : null;
        $perPage = min($request->per_page ?? 20, 100);

        $paginator = $this->service->listPending($technicianId, ['per_page' => $perPage]);

        return response()->json([
            'data' => AppointmentResource::collection($paginator->items()),
            'meta' => [
                'next_cursor' => $paginator->nextCursor()?->encode(),
                'prev_cursor' => $paginator->previousCursor()?->encode(),
            ],
        ]);
    }

    public function confirm(string $uuid): JsonResponse
    {
        $appointment = $this->service->find($uuid);
        $this->authorize('confirm', $appointment);

        return (new AppointmentResource($this->service->confirm($appointment)))->response();
    }

    public function cancel(CancelAppointmentRequest $request, string $uuid): JsonResponse
    {
        $appointment = $this->service->findWithTrashed($uuid);
        $this->authorize('cancel', $appointment);

        return (new AppointmentResource(
            $this->service->cancel($appointment, $request->validated('reason'))
        ))->response();
    }

    public function reschedule(RescheduleAppointmentRequest $request, string $uuid): JsonResponse
    {
        $appointment = $this->service->findWithTrashed($uuid);
        $this->authorize('reschedule', $appointment);

        return (new AppointmentResource(
            $this->service->reschedule($appointment, $request->validated())
        ))->response();
    }
}
