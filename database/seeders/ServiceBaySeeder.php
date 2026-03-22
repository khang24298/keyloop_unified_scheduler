<?php

namespace Database\Seeders;

use App\Models\Dealership;
use App\Models\ServiceBay;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class ServiceBaySeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $dealerships = Dealership::all();

        foreach ($dealerships as $dealership) {
            for ($i = 1; $i <= 5; $i++) {
                $bayType = match ($i) {
                    1, 2, 3 => 'general',
                    4 => 'electric',
                    5 => 'bodywork',
                };

                ServiceBay::create([
                    'uuid' => (string) Str::uuid(),
                    'dealership_id' => $dealership->id,
                    'name' => "Bay {$i}",
                    'bay_type' => $bayType,
                    'status' => 'active',
                ]);
            }
        }
    }
}
