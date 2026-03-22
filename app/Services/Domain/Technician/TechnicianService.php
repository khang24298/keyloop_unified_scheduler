<?php

namespace App\Services\Domain\Technician;

use App\Models\Dealership;
use App\Models\ServiceType;
use App\Models\Technician;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TechnicianService
{
    public function register(array $data): Technician
    {
        return DB::transaction(function () use ($data) {
            $dealership = Dealership::where('uuid', $data['dealership_uuid'])->firstOrFail();

            $user = User::create([
                'uuid'     => (string) Str::uuid(),
                'name'     => "{$data['first_name']} {$data['last_name']}",
                'email'    => $data['email'],
                'password' => bcrypt($data['password']),
                'role'     => 'technician',
            ]);

            $technician = Technician::create([
                'dealership_id' => $dealership->id,
                'user_id'       => $user->id,
                'first_name'    => $data['first_name'],
                'last_name'     => $data['last_name'],
                'email'         => $data['email'],
                'status'        => $data['status'] ?? 'active',
            ]);

            if (!empty($data['specialization_uuids'])) {
                $ids = ServiceType::whereIn('uuid', $data['specialization_uuids'])->pluck('id');
                $technician->specializations()->attach($ids);
            }

            return $technician->load('dealership', 'specializations');
        });
    }
}
