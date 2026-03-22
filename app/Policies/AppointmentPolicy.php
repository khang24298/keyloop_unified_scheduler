<?php

namespace App\Policies;

use App\Models\Appointment;
use App\Models\User;

class AppointmentPolicy
{
    public function view(User $user, Appointment $appointment): bool
    {
        return $user->isServiceAdvisor()
            || ($user->isCustomer() && $appointment->customer_id === $user->customer?->id)
            || ($user->isTechnician() && $appointment->technician_id === $user->technician?->id);
    }

    public function confirm(User $user, Appointment $appointment): bool
    {
        return $user->isServiceAdvisor()
            || ($user->isTechnician() && $appointment->technician_id === $user->technician?->id);
    }

    public function cancel(User $user, Appointment $appointment): bool
    {
        return $user->isServiceAdvisor()
            || ($user->isCustomer() && $appointment->customer_id === $user->customer?->id);
    }

    public function reschedule(User $user, Appointment $appointment): bool
    {
        return $user->isServiceAdvisor()
            || ($user->isCustomer() && $appointment->customer_id === $user->customer?->id);
    }
}
