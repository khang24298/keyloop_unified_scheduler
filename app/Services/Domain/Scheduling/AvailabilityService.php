<?php

namespace App\Services\Domain\Scheduling;

use App\Models\Appointment;
use App\Models\ServiceBay;
use App\Models\ServiceType;
use App\Models\Technician;
use App\Enums\AppointmentStatus;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class AvailabilityService
{
    private const SLOT_CACHE_TTL = 60;

    private const RESOURCE_CACHE_TTL = 30;

    private const SLOT_INTERVAL_MINS = 30;

    private const ACTIVE_STATUSES = [
        AppointmentStatus::PENDING,
        AppointmentStatus::CONFIRMED,
        AppointmentStatus::IN_PROGRESS,
    ];

    public function getSlots(string $dealershipUuid, string $serviceTypeUuid, string $date): array
    {
        $cacheKey = "slots:{$dealershipUuid}:{$serviceTypeUuid}:{$date}";

        return Cache::tags(['availability', "dealership:{$dealershipUuid}"])
            ->remember($cacheKey, self::SLOT_CACHE_TTL, function () use ($dealershipUuid, $serviceTypeUuid, $date) {
                return $this->computeSlots($dealershipUuid, $serviceTypeUuid, $date);
            });
    }

    public function getAvailableBays(string $dealershipUuid, Carbon $start, Carbon $end): Collection
    {
        return ServiceBay::where('status', 'active')
            ->whereHas('dealership', fn (Builder $q) => $q->where('uuid', $dealershipUuid))
            ->whereDoesntHave('appointments', fn (Builder $q) => $this->overlaps($q->whereIn('status', self::ACTIVE_STATUSES), $start, $end))
            ->get();
    }

    public function getAvailableTechnicians(string $dealershipUuid, string $serviceTypeUuid, Carbon $start, Carbon $end): Collection
    {
        return Technician::where('status', 'active')
            ->whereHas('dealership', fn (Builder $q) => $q->where('uuid', $dealershipUuid))
            ->whereHas('specializations', fn (Builder $q) => $q->where('service_types.uuid', $serviceTypeUuid))
            ->whereDoesntHave('appointments', fn (Builder $q) => $this->overlaps($q->whereIn('status', self::ACTIVE_STATUSES), $start, $end))
            ->get();
    }

    public function isBayFree(string $bayUuid, Carbon $start, Carbon $end): bool
    {
        return ! Appointment::whereHas('serviceBay', fn (Builder $q) => $q->where('uuid', $bayUuid))
            ->where(fn (Builder $q) => $this->overlaps($q, $start, $end))
            ->whereIn('status', ['pending', 'confirmed', 'in_progress'])
            ->exists();
    }

    public function isTechnicianFree(string $technicianUuid, Carbon $start, Carbon $end): bool
    {
        return ! Appointment::whereHas('technician', fn (Builder $q) => $q->where('uuid', $technicianUuid))
            ->where(fn (Builder $q) => $this->overlaps($q, $start, $end))
            ->whereIn('status', ['pending', 'confirmed', 'in_progress'])
            ->exists();
    }

    public function invalidate(string $dealershipUuid): void
    {
        Cache::tags(["dealership:{$dealershipUuid}"])->flush();
    }

    private function overlaps(Builder $query, Carbon $start, Carbon $end): Builder
    {
        // Overlap condition: existing.start < new.end AND existing.end > new.start
        return $query->where('scheduled_start_at', '<', $end)
            ->where('scheduled_end_at', '>', $start);
    }

    private function computeSlots(string $dealershipUuid, string $serviceTypeUuid, string $date): array
    {
        $serviceType = ServiceType::where('uuid', $serviceTypeUuid)->firstOrFail();
        $duration = $serviceType->estimated_duration_minutes;
        $slots = [];

        $cursor = Carbon::parse("{$date} 08:00:00", 'UTC');
        $dayEnd = Carbon::parse("{$date} 18:00:00", 'UTC');

        while ($cursor->copy()->addMinutes($duration)->lte($dayEnd)) {
            $slotEnd = $cursor->copy()->addMinutes($duration);
            $availableBays = $this->getAvailableBays($dealershipUuid, $cursor, $slotEnd);
            $availableTechnicians = $this->getAvailableTechnicians($dealershipUuid, $serviceTypeUuid, $cursor, $slotEnd);

            if ($availableBays->isNotEmpty() && $availableTechnicians->isNotEmpty()) {
                $slots[] = [
                    'slot_start' => $cursor->toIso8601String(),
                    'slot_end' => $slotEnd->toIso8601String(),
                    'available_technicians_count' => $availableTechnicians->count(),
                    'available_bays_count' => $availableBays->count(),
                ];
            }

            $cursor->addMinutes(self::SLOT_INTERVAL_MINS);
        }

        return $slots;
    }
}
