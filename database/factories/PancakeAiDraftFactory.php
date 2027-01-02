<?php

namespace Database\Factories;

use App\Models\PancakeAiDraft;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PancakeAiDraft>
 */
class PancakeAiDraftFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'page_id' => 'page-1',
            'customer_name' => fake()->name(),
            'customer_message' => 'Magkano po ulit yung 2 bottles?',
            'action' => PancakeAiDraft::REPLY,
            'shortcut' => 'decpromo',
            'draft' => 'Ito po ang promos natin ngayon.',
        ];
    }
}
