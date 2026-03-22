<?php

namespace Database\Seeders;

use App\Models\ServiceType;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class ServiceTypeSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $serviceTypes = [
            [
                'uuid' => (string) Str::uuid(),
                'name' => 'Oil Change',
                'description' => 'Standard oil and filter change service',
                'estimated_duration_minutes' => 30,
            ],
            [
                'uuid' => (string) Str::uuid(),
                'name' => 'Brake Service',
                'description' => 'Complete brake inspection and pad replacement',
                'estimated_duration_minutes' => 90,
            ],
            [
                'uuid' => (string) Str::uuid(),
                'name' => 'Tire Rotation',
                'description' => 'Rotate tires and check tire pressure',
                'estimated_duration_minutes' => 45,
            ],
            [
                'uuid' => (string) Str::uuid(),
                'name' => 'Engine Diagnostic',
                'description' => 'Comprehensive engine diagnostic scan',
                'estimated_duration_minutes' => 60,
            ],
            [
                'uuid' => (string) Str::uuid(),
                'name' => 'Transmission Service',
                'description' => 'Transmission fluid change and inspection',
                'estimated_duration_minutes' => 120,
            ],
        ];

        foreach ($serviceTypes as $serviceType) {
            ServiceType::create($serviceType);
        }
    }
}
