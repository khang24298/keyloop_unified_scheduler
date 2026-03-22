<?php

namespace App\Http\Requests\Appointment;

use Illuminate\Foundation\Http\FormRequest;

class RescheduleAppointmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'technician_uuid'    => ['required', 'string', 'uuid'],
            'service_bay_uuid'   => ['required', 'string', 'uuid'],
            'scheduled_start_at' => ['required', 'date', 'after_or_equal:now'],
        ];
    }
}
