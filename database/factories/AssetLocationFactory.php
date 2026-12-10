<?php

namespace Database\Factories;

use App\Models\AssetLocation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AssetLocation>
 */
class AssetLocationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'LOKASI '.strtoupper(fake()->unique()->bothify('??###')),
        ];
    }
}
