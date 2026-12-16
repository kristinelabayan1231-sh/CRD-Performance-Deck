<?php

namespace Database\Factories;

use App\Models\SmsReservation;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SmsReservation>
 */
class SmsReservationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'phone_key' => '9'.fake()->numerify('#########'),
            'user_id' => User::factory(),
            'process_on' => now(config('segmentation.timezone'))->addDays(3)->toDateString(),
            'note' => null,
        ];
    }
}
