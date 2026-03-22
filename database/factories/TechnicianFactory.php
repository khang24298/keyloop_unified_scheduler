<?php

namespace Database\Factories;

use App\Models\Dealership;
use App\Models\Technician;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Technician>
 */
class TechnicianFactory extends Factory
{
    protected $model = Technician::class;

    public function definition(): array
    {
        return [
            'uuid'           => (string) Str::uuid(),
            'dealership_id'  => Dealership::factory(),
            'first_name'     => $this->faker->firstName(),
            'last_name'      => $this->faker->lastName(),
            'email'          => $this->faker->unique()->safeEmail(),
            'status'         => 'active',
        ];
    }
}
