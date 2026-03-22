<?php

namespace App\Http\Requests\Availability;

use Illuminate\Foundation\Http\FormRequest;

class GetTechniciansRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'dealership_uuid' => 'required|uuid|exists:dealerships,uuid',
            'service_type_uuid' => 'required|uuid|exists:service_types,uuid',
            'start_at' => 'required|date|after_or_equal:now',
            'end_at' => 'required|date|after:start_at',
        ];
    }
}
