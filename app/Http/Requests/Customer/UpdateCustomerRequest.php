<?php

namespace App\Http\Requests\Customer;

use Illuminate\Foundation\Http\FormRequest;

class UpdateCustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user->isServiceAdvisor()) {
            return true;
        }

        // Customer can only update their own profile
        // Customers can only update their own profile
        return $user->isCustomer() && $this->route('uuid') === $user->customer?->uuid;
    }

    public function rules(): array
    {
        return [
            'first_name' => ['sometimes', 'string', 'max:100'],
            'last_name' => ['sometimes', 'string', 'max:100'],
            'phone' => ['sometimes', 'string', 'max:30'],
        ];
    }
}
