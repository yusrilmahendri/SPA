<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class ContactFactory extends Factory
{
    public function definition(): array
    {
        return ['name' => fake()->name(), 'phone' => fake()->unique()->numerify('+62812########'), 'status' => 'active', 'consent' => true, 'source' => 'Form', 'consent_at' => now()];
    }
}
