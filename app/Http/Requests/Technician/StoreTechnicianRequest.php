<?php

namespace App\Http\Requests\Technician;

use Illuminate\Foundation\Http\FormRequest;

class StoreTechnicianRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isServiceAdvisor() ?? false;
    }

    public function rules(): array
    {
        return [
            'dealership_uuid'        => ['required', 'string', 'exists:dealerships,uuid'],
            'first_name'             => ['required', 'string', 'max:100'],
            'last_name'              => ['required', 'string', 'max:100'],
            'email'                  => ['required', 'email', 'unique:technicians,email', 'unique:users,email'],
            'phone'                  => ['required', 'string', 'max:30'],
            'password'               => ['required', 'string', 'min:8', 'confirmed'],
            'status'                 => ['sometimes', 'in:active,on_leave,inactive'],
            'specialization_uuids'   => ['sometimes', 'array'],
            'specialization_uuids.*' => ['string', 'exists:service_types,uuid'],
        ];
    }
}
