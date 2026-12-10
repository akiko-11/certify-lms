<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\AnnouncementTargetType;
use App\Models\Announcement;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Announcement> */
final class AnnouncementFactory extends Factory
{
    public function definition(): array
    {
        return [
            'title' => fake()->sentence(),
            'body' => fake()->paragraph(),
            'target_type' => AnnouncementTargetType::AllStudents,
            'created_by_user_id' => User::factory()->admin(),
            'created_by_name' => fn (array $attributes) => User::query()->find($attributes['created_by_user_id'])?->name,
            'dispatched_count' => 0,
            'dispatched_at' => now(),
            'submission_token' => (string) Str::uuid(),
        ];
    }
}
