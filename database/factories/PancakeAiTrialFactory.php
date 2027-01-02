<?php

namespace Database\Factories;

use App\Models\PancakeAiTrial;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PancakeAiTrial>
 */
class PancakeAiTrialFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'page_id' => 'page-'.fake()->unique()->numberBetween(1, 99999),
            'starts_on' => now()->toDateString(),
            'days' => 7,
            'complaint_limit' => 2,
        ];
    }
}
