<?php

namespace Database\Factories;

use App\Models\PancakeInboxChat;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PancakeInboxChat>
 */
class PancakeInboxChatFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'page_id' => (string) fake()->numerify('1############'),
            'conversation_id' => fake()->numerify('1############_##########'),
            'customer_name' => fake()->name(),
            'phone_key' => '9'.fake()->numerify('#########'),
            'snippet' => fake()->sentence(),
            'last_message_at' => now()->subMinutes(fake()->numberBetween(1, 600)),
            'last_from_customer' => true,
            'seen' => false,
            'tags' => [],
        ];
    }

    public function read(): static
    {
        return $this->state(['seen' => true]);
    }
}
