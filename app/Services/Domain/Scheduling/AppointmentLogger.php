<?php

namespace App\Services\Domain\Scheduling;

use App\Models\Appointment;
use Illuminate\Support\Facades\Log;

class AppointmentLogger
{
    public function created(Appointment $appointment, float $durationMs): void
    {
        Log::channel('appointments')->info('appointment.created', [
            'appointment_uuid' => $appointment->uuid,
            'customer_uuid' => $appointment->customer->uuid,
            'dealership_uuid' => $appointment->dealership->uuid,
            'service_type' => $appointment->serviceType->name,
            'duration_ms' => round($durationMs, 2),
        ]);
    }

    public function confirmed(Appointment $appointment): void
    {
        Log::channel('appointments')->info('appointment.confirmed', [
            'appointment_uuid' => $appointment->uuid,
            'customer_uuid' => $appointment->customer->uuid,
            'dealership_uuid' => $appointment->dealership->uuid,
        ]);
    }

    public function cancelled(Appointment $appointment, string $reason): void
    {
        Log::channel('appointments')->info('appointment.cancelled', [
            'appointment_uuid' => $appointment->uuid,
            'customer_uuid' => $appointment->customer->uuid,
            'dealership_uuid' => $appointment->dealership->uuid,
            'reason' => $reason,
        ]);
    }

    public function rescheduled(Appointment $appointment, string $oldStart, string $newStart): void
    {
        Log::channel('appointments')->info('appointment.rescheduled', [
            'appointment_uuid' => $appointment->uuid,
            'dealership_uuid' => $appointment->dealership->uuid,
            'old_start' => $oldStart,
            'new_start' => $newStart,
        ]);
    }

    public function slotConflict(string $dealershipUuid, string $serviceTypeUuid, string $requestedStart, string $conflictType): void
    {
        Log::channel('appointments')->warning('slot.conflict', [
            'dealership_uuid' => $dealershipUuid,
            'service_type_uuid' => $serviceTypeUuid,
            'requested_start' => $requestedStart,
            'conflict_type' => $conflictType,
        ]);
    }
}
