<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class AiChatDailyUsageFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory()->student()->inProgress(),
            'usage_date' => now('Asia/Tokyo')->toDateString(),
            'send_count' => 0,
        ];
    }
}
