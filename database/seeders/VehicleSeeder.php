<?php

namespace Database\Seeders;

use App\Models\Customer;
use App\Models\Vehicle;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class VehicleSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $customers = Customer::all();

        $vehicleTemplates = [
            ['make' => 'Honda', 'model' => 'Civic', 'year' => 2022],
            ['make' => 'Honda', 'model' => 'Accord', 'year' => 2021],
            ['make' => 'Toyota', 'model' => 'Camry', 'year' => 2023],
            ['make' => 'Toyota', 'model' => 'RAV4', 'year' => 2022],
            ['make' => 'Ford', 'model' => 'F-150', 'year' => 2023],
            ['make' => 'Ford', 'model' => 'Mustang', 'year' => 2021],
            ['make' => 'BMW', 'model' => '3 Series', 'year' => 2022],
            ['make' => 'BMW', 'model' => 'X5', 'year' => 2023],
            ['make' => 'Tesla', 'model' => 'Model 3', 'year' => 2023],
            ['make' => 'Tesla', 'model' => 'Model Y', 'year' => 2022],
        ];

        $licensePlates = [
            'ABC1234', 'XYZ5678', 'DEF9012', 'GHI3456', 'JKL7890',
            'MNO2345', 'PQR6789', 'STU0123', 'VWX4567', 'YZA8901',
            null, null, null, // Some vehicles without license plates
        ];

        $vehicleIndex = 0;

        foreach ($customers as $customer) {
            $vehicleCount = rand(2, 3);

            for ($i = 0; $i < $vehicleCount; $i++) {
                $template = $vehicleTemplates[$vehicleIndex % count($vehicleTemplates)];
                $licensePlate = $licensePlates[$vehicleIndex % count($licensePlates)];

                Vehicle::create([
                    'uuid' => (string) Str::uuid(),
                    'customer_id' => $customer->id,
                    'vin' => $this->generateVin(),
                    'make' => $template['make'],
                    'model' => $template['model'],
                    'year' => $template['year'],
                    'license_plate' => $licensePlate,
                ]);

                $vehicleIndex++;
            }
        }
    }

    /**
     * Generate a realistic VIN (17 alphanumeric characters, excluding I, O, Q).
     */
    private function generateVin(): string
    {
        $chars = 'ABCDEFGHJKLMNPRSTUVWXYZ0123456789';
        $vin = '';

        for ($i = 0; $i < 17; $i++) {
            $vin .= $chars[rand(0, strlen($chars) - 1)];
        }

        return $vin;
    }
}
