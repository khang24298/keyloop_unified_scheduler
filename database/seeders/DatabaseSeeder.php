<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // Seed domain data in dependency order
        $this->call([
            DealershipSeeder::class,
            ServiceTypeSeeder::class,
            ServiceBaySeeder::class,
            TechnicianSeeder::class,
            CustomerSeeder::class,
            VehicleSeeder::class,
        ]);

        // Create test customer user with linked Customer profile + vehicle
        $customerUser = new User([
            'name' => 'Test Customer',
            'email' => 'customer@example.com',
            'password' => bcrypt('password'),
            'role' => 'customer',
        ]);
        $customerUser->uuid = (string) Str::uuid();
        $customerUser->save();

        $customerProfile = \App\Models\Customer::create([
            'uuid'       => (string) Str::uuid(),
            'user_id'    => $customerUser->id,
            'first_name' => 'Test',
            'last_name'  => 'Customer',
            'email'      => 'customer@example.com',
            'phone'      => '+1-555-9999',
        ]);

        $testVehicle = \App\Models\Vehicle::create([
            'uuid'        => (string) Str::uuid(),
            'customer_id' => $customerProfile->id,
            'vin'         => 'TESTVIN0000000001',
            'make'        => 'Toyota',
            'model'       => 'Camry',
            'year'        => 2022,
        ]);

        $customerToken = $customerUser->createToken('mobile-app');
        $this->command->info('Customer Token: '.$customerToken->plainTextToken);
        $this->command->info('Customer UUID: '.$customerProfile->uuid);
        $this->command->info('Vehicle UUID: '.$testVehicle->uuid);

        // Create test service advisor user
        $advisor = new User([
            'name' => 'Test Advisor',
            'email' => 'advisor@example.com',
            'password' => bcrypt('password'),
            'role' => 'service_advisor',
        ]);
        $advisor->uuid = (string) Str::uuid();
        $advisor->save();

        $advisorToken = $advisor->createToken('web-dashboard');
        $this->command->info('Advisor Token: '.$advisorToken->plainTextToken);
    }
}
