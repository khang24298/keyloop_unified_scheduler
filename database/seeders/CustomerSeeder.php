<?php

namespace Database\Seeders;

use App\Models\Customer;
use App\Models\CustomerPreference;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class CustomerSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $customers = [
            [
                'uuid' => (string) Str::uuid(),
                'first_name' => 'Alice',
                'last_name' => 'Anderson',
                'email' => 'alice.anderson@example.com',
                'phone' => '+1-555-0101',
                'preferences' => [
                    'preferred_contact_method' => 'email',
                    'marketing_opt_in' => 'true',
                ],
            ],
            [
                'uuid' => (string) Str::uuid(),
                'first_name' => 'Bob',
                'last_name' => 'Baker',
                'email' => 'bob.baker@example.com',
                'phone' => '+1-555-0102',
                'preferences' => [
                    'preferred_contact_method' => 'phone',
                ],
            ],
            [
                'uuid' => (string) Str::uuid(),
                'first_name' => 'Carol',
                'last_name' => 'Carter',
                'email' => 'carol.carter@example.com',
                'phone' => '+1-555-0103',
                'preferences' => [],
            ],
            [
                'uuid' => (string) Str::uuid(),
                'first_name' => 'Daniel',
                'last_name' => 'Davis',
                'email' => 'daniel.davis@example.com',
                'phone' => '+1-555-0104',
                'preferences' => [
                    'marketing_opt_in' => 'false',
                ],
            ],
            [
                'uuid' => (string) Str::uuid(),
                'first_name' => 'Emma',
                'last_name' => 'Evans',
                'email' => 'emma.evans@example.com',
                'phone' => '+1-555-0105',
                'preferences' => [
                    'preferred_contact_method' => 'sms',
                    'marketing_opt_in' => 'true',
                ],
            ],
        ];

        foreach ($customers as $customerData) {
            $preferences = $customerData['preferences'];
            unset($customerData['preferences']);

            $customer = Customer::create($customerData);

            foreach ($preferences as $key => $value) {
                CustomerPreference::create([
                    'customer_id' => $customer->id,
                    'key' => $key,
                    'value' => $value,
                ]);
            }
        }
    }
}
