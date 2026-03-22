<?php

namespace Database\Seeders;

use App\Models\Dealership;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class DealershipSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $dealerships = [
            [
                'uuid' => (string) Str::uuid(),
                'name' => 'Downtown Auto Service',
                'address' => '123 Broadway',
                'city' => 'New York',
                'phone' => '+1-212-555-0100',
                'timezone' => 'America/New_York',
            ],
            [
                'uuid' => (string) Str::uuid(),
                'name' => 'Westside Motors',
                'address' => '456 Sunset Boulevard',
                'city' => 'Los Angeles',
                'phone' => '+1-310-555-0200',
                'timezone' => 'America/Los_Angeles',
            ],
        ];

        foreach ($dealerships as $dealership) {
            Dealership::create($dealership);
        }
    }
}
