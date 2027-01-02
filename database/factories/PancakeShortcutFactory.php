<?php

namespace Database\Factories;

use App\Models\PancakeShortcut;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PancakeShortcut>
 */
class PancakeShortcutFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => null,
            'keyword' => fake()->unique()->lexify('??????'),
            'text' => fake()->sentence(),
        ];
    }

    public function ownedBy(User $user): static
    {
        return $this->state(fn () => ['user_id' => $user->id]);
    }
}
