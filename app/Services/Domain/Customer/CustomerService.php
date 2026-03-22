<?php

namespace App\Services\Domain\Customer;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CustomerService
{
    private const CACHE_TTL = 300;

    public function register(array $data): Customer
    {
        return DB::transaction(function () use ($data) {
            // Create user account first
            $user = User::create([
                'uuid' => Str::uuid()->toString(),
                'name' => "{$data['first_name']} {$data['last_name']}",
                'email' => $data['email'],
                'password' => bcrypt($data['password']),
                'role' => 'customer',
            ]);

            // Create customer profile linked to user
            $customer = Customer::create([
                'uuid' => Str::uuid()->toString(),
                'user_id' => $user->id,
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'email' => $data['email'],
                'phone' => $data['phone'],
            ]);

            return $customer;
        });
    }

    public function update(Customer $customer, array $data): Customer
    {
        $customer->update(array_filter([
            'first_name' => $data['first_name'] ?? null,
            'last_name' => $data['last_name'] ?? null,
            'phone' => $data['phone'] ?? null,
        ]));

        Cache::forget("customer:{$customer->uuid}");

        return $customer->fresh();
    }

    public function findByUuid(string $uuid): Customer
    {
        $data = Cache::remember("customer:{$uuid}", self::CACHE_TTL, function () use ($uuid) {
            $c = Customer::where('uuid', $uuid)->firstOrFail();

            return $c->makeVisible('id')->toArray();
        });

        $model = Customer::newModelInstance()->forceFill($data);
        $model->exists = true;

        return $model->syncOriginal();
    }
}
