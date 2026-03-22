<?php

namespace App\Http\Requests\Vehicle;

use Illuminate\Foundation\Http\FormRequest;

class StoreVehicleRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user->isServiceAdvisor()) {
            return true;
        }

        return $user->isCustomer() && $this->route('uuid') === $user->customer?->uuid;
    }

    public function rules(): array
    {
        return [
            'vin' => ['required', 'string', 'regex:/^[A-HJ-NPR-Z0-9]{17}$/i', 'unique:vehicles,vin'],
            'make' => ['required', 'string', 'max:100'],
            'model' => ['required', 'string', 'max:100'],
            'year' => ['required', 'integer', 'min:1900', 'max:' . (date('Y') + 1)],
            'license_plate' => ['nullable', 'string', 'max:20'],
        ];
    }
}
