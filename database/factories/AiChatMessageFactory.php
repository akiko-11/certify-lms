<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\AiChatMessageRole;
use App\Enums\AiChatMessageStatus;
use App\Models\AiChatConversation;
use Illuminate\Database\Eloquent\Factories\Factory;

class AiChatMessageFactory extends Factory
{
    public function definition(): array
    {
        return [
            'conversation_id' => AiChatConversation::factory(),
            'position' => 1,
            'role' => AiChatMessageRole::User,
            'status' => AiChatMessageStatus::Completed,
            'content' => fake()->sentence(),
        ];
    }
}
