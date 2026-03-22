<?php

namespace App\Services\Domain\Vehicle;

use App\Models\Customer;
use App\Models\Vehicle;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

class VehicleService
{
    public function addToCustomer(Customer $customer, array $data): Vehicle
    {
        return $customer->vehicles()->create([
            'uuid' => Str::uuid()->toString(),
            'vin' => strtoupper($data['vin']),
            'make' => $data['make'],
            'model' => $data['model'],
            'year' => $data['year'],
            'license_plate' => $data['license_plate'] ?? null,
        ]);
    }

    public function listForCustomer(Customer $customer): Collection
    {
        return $customer->vehicles()->orderBy('year', 'desc')->get();
    }

    public function findByUuid(string $uuid): Vehicle
    {
        return Vehicle::where('uuid', $uuid)->firstOrFail();
    }

    public function remove(Vehicle $vehicle): void
    {
        $vehicle->delete();
    }
}
