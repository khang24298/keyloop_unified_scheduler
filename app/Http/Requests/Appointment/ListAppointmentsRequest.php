<?php

namespace App\Http\Requests\Appointment;

use Illuminate\Foundation\Http\FormRequest;

class ListAppointmentsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'customer_uuid' => ['nullable', 'uuid', 'exists:customers,uuid'],
            'dealership_uuid' => ['nullable', 'uuid', 'exists:dealerships,uuid'],
            'technician_uuid' => ['nullable', 'uuid', 'exists:technicians,uuid'],
            'status' => ['nullable', 'string', 'in:pending,confirmed,in_progress,completed,cancelled'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
