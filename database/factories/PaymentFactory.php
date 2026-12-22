<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\PaymentStatus;
use App\Models\MeetingPack;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Payment> */
class PaymentFactory extends Factory
{
    protected $model = Payment::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory()->student(),
            'meeting_pack_id' => MeetingPack::factory(),
            'pack_name' => fn (array $attributes) => MeetingPack::findOrFail($attributes['meeting_pack_id'])->name,
            'quantity' => fn (array $attributes) => MeetingPack::findOrFail($attributes['meeting_pack_id'])->meeting_count,
            'amount' => fn (array $attributes) => MeetingPack::findOrFail($attributes['meeting_pack_id'])->price,
            'currency' => 'jpy',
            'status' => PaymentStatus::Pending,
            'operation_id' => (string) Str::ulid(),
        ];
    }

    public function pending(): static
    {
        return $this->state(fn () => [
            'status' => PaymentStatus::Pending,
            'stripe_checkout_session_id' => null,
            'stripe_payment_intent_id' => null,
            'paid_at' => null,
        ]);
    }

    public function completed(): static
    {
        return $this->state(fn () => [
            'status' => PaymentStatus::Completed,
            'stripe_checkout_session_id' => 'cs_test_'.Str::ulid(),
            'stripe_payment_intent_id' => 'pi_test_'.Str::ulid(),
            'paid_at' => now(),
        ]);
    }

    public function failed(): static
    {
        return $this->pending()->state(['status' => PaymentStatus::Failed]);
    }

    public function refunded(): static
    {
        return $this->completed()->state(['status' => PaymentStatus::Refunded]);
    }
}
