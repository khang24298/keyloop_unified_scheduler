<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // Create test customer
        $customer = new User([
            'name' => 'Test Customer',
            'email' => 'customer@example.com',
            'password' => bcrypt('password'),
            'role' => 'customer',
        ]);
        $customer->uuid = (string) \Illuminate\Support\Str::uuid();
        $customer->save();

        $customerToken = $customer->createToken('mobile-app');
        $this->command->info('Customer Token: ' . $customerToken->plainTextToken);

        // Create test service advisor
        $advisor = new User([
            'name' => 'Test Advisor',
            'email' => 'advisor@example.com',
            'password' => bcrypt('password'),
            'role' => 'service_advisor',
        ]);
        $advisor->uuid = (string) \Illuminate\Support\Str::uuid();
        $advisor->save();

        $advisorToken = $advisor->createToken('web-dashboard');
        $this->command->info('Advisor Token: ' . $advisorToken->plainTextToken);
    }
}
