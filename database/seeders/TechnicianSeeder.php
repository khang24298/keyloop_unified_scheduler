<?php

namespace Database\Seeders;

use App\Models\Dealership;
use App\Models\ServiceType;
use App\Models\Technician;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class TechnicianSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $dealerships = Dealership::all();
        $serviceTypes = ServiceType::all();

        $technicianNames = [
            ['first_name' => 'John', 'last_name' => 'Smith'],
            ['first_name' => 'Sarah', 'last_name' => 'Johnson'],
            ['first_name' => 'Michael', 'last_name' => 'Williams'],
            ['first_name' => 'Emily', 'last_name' => 'Brown'],
            ['first_name' => 'David', 'last_name' => 'Jones'],
        ];

        foreach ($dealerships as $dealership) {
            foreach ($technicianNames as $name) {
                $email = strtolower($name['first_name'].'.'.$name['last_name'])
                    .'@'.strtolower(str_replace(' ', '', $dealership->name)).'.com';

                $technician = Technician::create([
                    'uuid' => (string) Str::uuid(),
                    'dealership_id' => $dealership->id,
                    'first_name' => $name['first_name'],
                    'last_name' => $name['last_name'],
                    'email' => $email,
                    'status' => 'active',
                ]);

                // Assign 2-3 random specializations per technician
                $specializationCount = rand(2, 3);
                $randomSpecializations = $serviceTypes->random($specializationCount);

                foreach ($randomSpecializations as $serviceType) {
                    $technician->specializations()->attach($serviceType->id);
                }
            }
        }
    }
}
