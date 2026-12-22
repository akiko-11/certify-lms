<?php

declare(strict_types=1);

namespace Tests\Unit\Policies;

use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\TestCase;

class PaymentPolicyTest extends TestCase
{
    public function test_only_the_active_student_who_owns_the_payment_can_view_it(): void
    {
        $owner = User::factory()->student()->inProgress()->make(['id' => (string) Str::ulid()]);
        $payment = new Payment(['user_id' => $owner->id]);

        $this->assertTrue(Gate::forUser($owner)->allows('view', $payment));
        $this->assertFalse(Gate::forUser(User::factory()->student()->inProgress()->make([
            'id' => (string) Str::ulid(),
        ]))->allows('view', $payment));

        foreach ([
            User::factory()->admin()->make(['id' => $owner->id]),
            User::factory()->coach()->make(['id' => $owner->id]),
            User::factory()->student()->graduated()->make(['id' => $owner->id]),
            User::factory()->student()->inProgress()->make(['id' => $owner->id, 'deleted_at' => now()]),
        ] as $ineligibleOwner) {
            $this->assertFalse(Gate::forUser($ineligibleOwner)->allows('view', $payment));
        }
    }
}
