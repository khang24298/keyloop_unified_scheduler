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
    public function __construct(private AvailabilityService $availability) {}

    /**
     * Book a new appointment — atomically re-checks availability.
     *
     * @throws SlotUnavailableException
     */
    public function book(array $data): Appointment
    {
        return DB::transaction(function () use ($data) {
            $customer    = Customer::where('uuid', $data['customer_uuid'])->firstOrFail();
            $vehicle     = Vehicle::where('uuid', $data['vehicle_uuid'])->firstOrFail();
            $serviceType = ServiceType::where('uuid', $data['service_type_uuid'])->firstOrFail();
            $technician  = Technician::where('uuid', $data['technician_uuid'])->lockForUpdate()->firstOrFail();
            $bay         = ServiceBay::where('uuid', $data['service_bay_uuid'])->lockForUpdate()->firstOrFail();

            $start = Carbon::parse($data['scheduled_start_at'], 'UTC');
            $end   = $start->copy()->addMinutes($serviceType->estimated_duration_minutes);

            if (! $this->availability->isBayFree($bay->uuid, $start, $end)) {
                throw new SlotUnavailableException("Service bay '{$bay->name}' is no longer available for this time slot.");
            }

            if (! $this->availability->isTechnicianFree($technician->uuid, $start, $end)) {
                throw new SlotUnavailableException("Technician '{$technician->first_name} {$technician->last_name}' is no longer available for this time slot.");
            }

            $appointment = Appointment::create([
                'uuid'               => Str::uuid()->toString(),
                'customer_id'        => $customer->id,
                'vehicle_id'         => $vehicle->id,
                'dealership_id'      => $bay->dealership_id,
                'service_type_id'    => $serviceType->id,
                'technician_id'      => $technician->id,
                'service_bay_id'     => $bay->id,
                'scheduled_start_at' => $start,
                'scheduled_end_at'   => $end,
                'status'             => AppointmentStatus::CONFIRMED->value,
                'notes'              => $data['notes'] ?? null,
            ]);

            $this->availability->invalidate($bay->dealership->uuid);

            return $appointment->load(['customer', 'vehicle', 'serviceType', 'technician', 'serviceBay']);
        });
    }

    /**
     * Cancel an appointment.
     *
     * @throws \InvalidArgumentException
     */
    public function cancel(Appointment $appointment, string $reason): Appointment
    {
        $status = AppointmentStatus::from($appointment->status);

        if ($status->isTerminal()) {
            throw new \InvalidArgumentException("Cannot cancel an appointment with status '{$appointment->status}'.");
        }

        $appointment->update([
            'status' => AppointmentStatus::CANCELLED->value,
            'notes'  => $appointment->notes . "\nCancellation reason: {$reason}",
        ]);

        $this->availability->invalidate($appointment->dealership->uuid);

        return $appointment->fresh();
    }

    /**
     * Reschedule an appointment — full re-availability check.
     *
     * @throws SlotUnavailableException
     */
    public function reschedule(Appointment $appointment, array $data): Appointment
    {
        return DB::transaction(function () use ($appointment, $data) {
            $technician = Technician::where('uuid', $data['technician_uuid'])->lockForUpdate()->firstOrFail();
            $bay        = ServiceBay::where('uuid', $data['service_bay_uuid'])->lockForUpdate()->firstOrFail();
            $start      = Carbon::parse($data['scheduled_start_at'], 'UTC');
            $end        = $start->copy()->addMinutes($appointment->serviceType->estimated_duration_minutes);

            if (! $this->availability->isBayFree($bay->uuid, $start, $end)) {
                throw new SlotUnavailableException("Service bay '{$bay->name}' is not available for the new time slot.");
            }

            if (! $this->availability->isTechnicianFree($technician->uuid, $start, $end)) {
                throw new SlotUnavailableException("Technician '{$technician->first_name} {$technician->last_name}' is not available for the new time slot.");
            }

            $appointment->update([
                'technician_id'      => $technician->id,
                'service_bay_id'     => $bay->id,
                'scheduled_start_at' => $start,
                'scheduled_end_at'   => $end,
                'status'             => AppointmentStatus::CONFIRMED->value,
            ]);

            $this->availability->invalidate($appointment->dealership->uuid);

            return $appointment->fresh()->load(['customer', 'vehicle', 'serviceType', 'technician', 'serviceBay']);
        });
    }

    public function find(string $uuid): Appointment
    {
        return Appointment::where('uuid', $uuid)
            ->with(['customer', 'vehicle', 'serviceType', 'technician', 'serviceBay', 'dealership'])
            ->firstOrFail();
    }

    public function listForCustomer(string $customerUuid, array $filters = []): CursorPaginator
    {
        $query = Appointment::whereHas('customer', fn ($q) => $q->where('uuid', $customerUuid))
            ->with(['serviceType', 'technician', 'serviceBay'])
            ->when(isset($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->when(isset($filters['from']),   fn ($q) => $q->where('scheduled_start_at', '>=', $filters['from']))
            ->when(isset($filters['to']),     fn ($q) => $q->where('scheduled_start_at', '<=', $filters['to']))
            ->orderBy('scheduled_start_at', 'desc');

        return $query->cursorPaginate($filters['per_page'] ?? 20);
    }
}
