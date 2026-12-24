<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Enums\PaymentStatus;
use App\Models\MeetingPack;
use App\Models\Payment;
use App\Models\User;
use App\Services\MeetingQuotaService;
use App\Services\StripeCheckoutClient;
use Database\Seeders\MeetingQuotaPurchaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MeetingQuotaPurchaseSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_samples_have_all_states_and_only_completed_grants_quota_once(): void
    {
        $fixed = User::factory()->student()->inProgress()->create(['email' => 'student@certify-lms.test', 'max_meetings' => 2]);
        $demo = User::factory()->student()->inProgress()->create(['max_meetings' => 0]);
        $unrelated = User::factory()->student()->inProgress()->create();
        MeetingPack::factory()->published()->withCount(3)->withPrice(3000)->create();
        $this->mock(StripeCheckoutClient::class)->shouldNotReceive('create');

        $seeder = app(MeetingQuotaPurchaseSeeder::class);
        $seeder->run([$demo->id]);
        $before = Payment::orderBy('id')->pluck('id')->all();
        $seeder->run([$demo->id]);

        $this->assertSame($before, Payment::orderBy('id')->pluck('id')->all());
        $this->assertDatabaseCount('payments', 8);
        $this->assertDatabaseCount('meeting_quota_transactions', 2);
        foreach ([$fixed, $demo] as $student) {
            $payments = $student->payments()->with('quotaTransaction')->get()->keyBy(fn (Payment $payment) => $payment->status->value);
            foreach (PaymentStatus::cases() as $status) {
                $payment = $payments[$status->value];
                $this->assertNull($payment->stripe_checkout_session_id);
                $this->assertSame($status === PaymentStatus::Completed, $payment->quotaTransaction !== null);
            }
            $this->assertSame($student->max_meetings + 3, app(MeetingQuotaService::class)->remaining($student));
        }
        $this->assertFalse($unrelated->payments()->exists());
    }
}
