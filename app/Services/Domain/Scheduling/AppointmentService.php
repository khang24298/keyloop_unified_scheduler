<?php

namespace App\Services\Domain\Scheduling;

use App\Enums\AppointmentStatus;
use App\Exceptions\SlotUnavailableException;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\ServiceBay;
use App\Models\ServiceType;
use App\Models\Technician;
use App\Models\Vehicle;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AppointmentService
{
    public function __construct(
        private AvailabilityService $availability,
        private AppointmentLogger $logger,
    ) {}

    /**
     * Book a new appointment — atomically re-checks availability.
     *
     * @throws SlotUnavailableException
     */
    public function book(array $data): Appointment
    {
        $startTime = microtime(true);

        $appointment = DB::transaction(function () use ($data) {
            $customer = Customer::where('uuid', $data['customer_uuid'])->firstOrFail();
            $vehicle = Vehicle::where('uuid', $data['vehicle_uuid'])->firstOrFail();
            $serviceType = ServiceType::where('uuid', $data['service_type_uuid'])->firstOrFail();
            $technician = Technician::where('uuid', $data['technician_uuid'])->lockForUpdate()->firstOrFail();
            $bay = ServiceBay::where('uuid', $data['service_bay_uuid'])->lockForUpdate()->firstOrFail();

            $start = Carbon::parse($data['scheduled_start_at'], 'UTC');
            $end = $start->copy()->addMinutes($serviceType->estimated_duration_minutes);

            if (! $technician->isQualifiedFor($serviceType->id)) {
                throw new SlotUnavailableException("Technician '{$technician->first_name} {$technician->last_name}' is not qualified for service type '{$serviceType->name}'.");
            }

            if (! $this->availability->isBayFree($bay->uuid, $start, $end)) {
                throw new SlotUnavailableException("Service bay '{$bay->name}' is no longer available for this time slot.");
            }

            if (! $this->availability->isTechnicianFree($technician->uuid, $start, $end)) {
                throw new SlotUnavailableException("Technician '{$technician->first_name} {$technician->last_name}' is no longer available for this time slot.");
            }

            $appointment = Appointment::create([
                'uuid' => Str::uuid()->toString(),
                'customer_id' => $customer->id,
                'vehicle_id' => $vehicle->id,
                'dealership_id' => $bay->dealership_id,
                'service_type_id' => $serviceType->id,
                'technician_id' => $technician->id,
                'service_bay_id' => $bay->id,
                'scheduled_start_at' => $start,
                'scheduled_end_at' => $end,
                'status' => AppointmentStatus::PENDING->value,
                'notes' => $data['notes'] ?? null,
            ]);

            $this->availability->invalidate($bay->dealership->uuid);

            return $appointment->load(['customer', 'vehicle', 'serviceType', 'technician', 'serviceBay', 'dealership']);
        });

        $this->logger->created($appointment, (microtime(true) - $startTime) * 1000);

        return $appointment;
    }

    /**
     * Confirm a pending appointment.
     *
     * @throws \InvalidArgumentException
     */
    public function confirm(Appointment $appointment): Appointment
    {
        if ($appointment->status !== AppointmentStatus::PENDING) {
            throw new \InvalidArgumentException(
                "Only pending appointments can be confirmed. Current status: {$appointment->status->value}"
            );
        }

        $appointment->update(['status' => AppointmentStatus::CONFIRMED->value]);

        $appointment = $appointment->fresh()->load(['customer', 'dealership']);
        $this->logger->confirmed($appointment);

        return $appointment;
    }

    /**
     * Cancel an appointment.
     *
     * @throws \InvalidArgumentException
     */
    public function cancel(Appointment $appointment, string $reason): Appointment
    {
        if ($appointment->status->isTerminal()) {
            throw new \InvalidArgumentException("Cannot cancel an appointment with status '{$appointment->status->value}'.");
        }

        $appointment->update([
            'status' => AppointmentStatus::CANCELLED->value,
            'notes' => $appointment->notes."\nCancellation reason: {$reason}",
        ]);

        // Soft delete the appointment
        $appointment->delete();

        $this->availability->invalidate($appointment->dealership->uuid);

        // Reload with trashed to return the soft-deleted appointment
        $result = Appointment::withTrashed()->where('uuid', $appointment->uuid)
            ->with(['customer', 'dealership'])
            ->first();

        $this->logger->cancelled($result, $reason);

        return $result;
    }

    /**
     * Reschedule an appointment — full re-availability check.
     *
     * @throws SlotUnavailableException
     */
    public function reschedule(Appointment $appointment, array $data): Appointment
    {
        return DB::transaction(function () use ($appointment, $data) {
            if ($appointment->status->isTerminal()) {
                throw new \InvalidArgumentException("Cannot reschedule a terminal appointment.");
            }

            $technician = Technician::where('uuid', $data['technician_uuid'])->lockForUpdate()->firstOrFail();
            $bay = ServiceBay::where('uuid', $data['service_bay_uuid'])->lockForUpdate()->firstOrFail();
            $start = Carbon::parse($data['scheduled_start_at'], 'UTC');
            $end = $start->copy()->addMinutes($appointment->serviceType->estimated_duration_minutes);

            if (! $technician->isQualifiedFor($appointment->service_type_id)) {
                throw new SlotUnavailableException("Technician '{$technician->first_name} {$technician->last_name}' is not qualified for service type '{$appointment->serviceType->name}'.");
            }

            if (! $this->availability->isBayFree($bay->uuid, $start, $end)) {
                throw new SlotUnavailableException("Service bay '{$bay->name}' is not available for the new time slot.");
            }

            if (! $this->availability->isTechnicianFree($technician->uuid, $start, $end)) {
                throw new SlotUnavailableException("Technician '{$technician->first_name} {$technician->last_name}' is not available for the new time slot.");
            }

            $oldStart = $appointment->scheduled_start_at->toIso8601String();

            $appointment->update([
                'technician_id' => $technician->id,
                'service_bay_id' => $bay->id,
                'scheduled_start_at' => $start,
                'scheduled_end_at' => $end,
            ]);

            $this->availability->invalidate($appointment->dealership->uuid);

            $result = $appointment->fresh()->load(['customer', 'vehicle', 'serviceType', 'technician', 'serviceBay', 'dealership']);

            $this->logger->rescheduled($result, $oldStart, $start->toIso8601String());

            return $result;
        });
    }

    public function find(string $uuid): Appointment
    {
        return Appointment::where('uuid', $uuid)
            ->with(['customer', 'vehicle', 'serviceType', 'technician', 'serviceBay', 'dealership'])
            ->firstOrFail();
    }

    public function findWithTrashed(string $uuid): Appointment
    {
        return Appointment::withTrashed()
            ->where('uuid', $uuid)
            ->with(['customer', 'vehicle', 'serviceType', 'technician', 'serviceBay', 'dealership'])
            ->firstOrFail();
    }

    public function listForCustomer(?string $customerUuid, ?int $technicianId = null, array $filters = []): CursorPaginator
    {
        $query = Appointment::when($customerUuid, fn ($q) => $q->whereHas('customer', fn ($q) => $q->where('uuid', $customerUuid)))
            ->when($technicianId, fn ($q) => $q->where('technician_id', $technicianId))
            ->with(['customer', 'vehicle', 'serviceType', 'technician', 'serviceBay'])
            ->when(isset($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->when(isset($filters['from']), fn ($q) => $q->whereDate('scheduled_start_at', '>=', $filters['from']))
            ->when(isset($filters['to']), fn ($q) => $q->whereDate('scheduled_start_at', '<=', $filters['to']))
            ->orderBy('scheduled_start_at', 'desc');

        return $query->cursorPaginate($filters['per_page'] ?? 20);
    }

    public function listPending(?int $technicianId, array $filters = []): CursorPaginator
    {
        return Appointment::where('status', AppointmentStatus::PENDING)
            ->when($technicianId, fn ($q) => $q->where('technician_id', $technicianId))
            ->with(['customer', 'vehicle', 'serviceType', 'technician', 'serviceBay'])
            ->orderBy('scheduled_start_at', 'asc')
            ->cursorPaginate($filters['per_page'] ?? 20);
    }
}
