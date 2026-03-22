<?php

namespace App\Http\Requests\Appointment;

use Illuminate\Foundation\Http\FormRequest;

class StoreAppointmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user->isServiceAdvisor()) {
            return true;
        }

        return $user->isCustomer() && $this->input('customer_uuid') === $user->customer?->uuid;
    }

    public function rules(): array
    {
        return [
            'customer_uuid' => ['required', 'string', 'exists:customers,uuid'],
            'vehicle_uuid' => ['required', 'string', 'exists:vehicles,uuid'],
            'service_type_uuid' => ['required', 'string', 'exists:service_types,uuid'],
            'technician_uuid' => ['required', 'string', 'exists:technicians,uuid'],
            'service_bay_uuid' => ['required', 'string', 'exists:service_bays,uuid'],
            'scheduled_start_at' => ['required', 'date', 'after_or_equal:now'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
