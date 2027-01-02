<?php

namespace Database\Factories;

use App\Models\PancakeInboxChat;
use App\Models\PancakeReadyOrder;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PancakeReadyOrder>
 */
class PancakeReadyOrderFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'pancake_inbox_chat_id' => PancakeInboxChat::factory(),
            'phone_key' => fn (array $attributes) => PancakeInboxChat::find($attributes['pancake_inbox_chat_id'])?->phone_key ?? '9'.fake()->numerify('#########'),
            'status' => PancakeReadyOrder::OPEN,
        ];
    }
}
