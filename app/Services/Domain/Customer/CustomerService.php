<?php

namespace App\Services\Domain\Customer;

use App\Models\Customer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class CustomerService
{
    private const CACHE_TTL = 300;

    public function register(array $data): Customer
    {
        return Customer::create([
            'uuid'       => Str::uuid()->toString(),
            'first_name' => $data['first_name'],
            'last_name'  => $data['last_name'],
            'email'      => $data['email'],
            'phone'      => $data['phone'],
        ]);
    }

    public function update(Customer $customer, array $data): Customer
    {
        $customer->update(array_filter([
            'first_name' => $data['first_name'] ?? null,
            'last_name'  => $data['last_name']  ?? null,
            'phone'      => $data['phone']       ?? null,
        ]));

        Cache::forget("customer:{$customer->uuid}");

        return $customer->fresh();
    }

    public function findByUuid(string $uuid): Customer
    {
        return Cache::remember("customer:{$uuid}", self::CACHE_TTL, fn () =>
            Customer::where('uuid', $uuid)->firstOrFail()
        );
    }
}
