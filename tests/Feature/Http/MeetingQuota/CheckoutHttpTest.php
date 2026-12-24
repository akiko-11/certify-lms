<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MeetingQuota;

use App\Enums\PaymentStatus;
use App\Exceptions\MeetingQuota\StripeCheckoutException;
use App\Models\Enrollment;
use App\Models\MeetingPack;
use App\Models\Payment;
use App\Models\User;
use App\Services\StripeCheckoutClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use PHPUnit\Framework\Attributes\Group;
use Stripe\Checkout\Session;
use Tests\Support\PurchaseConcurrencyWorker;
use Tests\TestCase;

class CheckoutHttpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['stripe.mode' => 'test', 'stripe.secret_key' => 'sk_test_fixture']);
    }

    public function test_only_saleable_public_packs_are_listed(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $sale = MeetingPack::factory()->published()->withPrice(50)->create(['name' => '購入可能なパック']);
        $free = MeetingPack::factory()->published()->withPrice(0)->create(['name' => '購入不可のパック']);

        $this->actingAs($student)->get('/meeting-quota/checkout')->assertOk()
            ->assertSee($sale->name)->assertDontSee($free->name);
    }

    public function test_guests_coaches_and_inactive_students_cannot_access_the_checkout_or_confirmation(): void
    {
        $this->get('/meeting-quota/checkout')->assertRedirect(route('login'));
        $this->actingAs(User::factory()->coach()->create())->get('/meeting-quota/checkout')->assertForbidden();
        $this->actingAs(User::factory()->student()->graduated()->create())->get('/meeting-quota/success')->assertForbidden();
        $this->post('/meeting-quota/checkout')->assertForbidden();
    }

    public function test_form_is_bound_to_the_student_and_validates_current_pack_contents(): void
    {
        $student = $this->student();
        $other = $this->student();
        $pack = MeetingPack::factory()->published()->withPrice(3000)->withCount(3)->create();
        $this->mock(StripeCheckoutClient::class)->shouldNotReceive('create');
        $token = $this->actingAs($student)->get('/meeting-quota/checkout')->viewData('tokens')[$pack->id];

        $this->postJson('/meeting-quota/checkout', ['purchase_token' => 'invalid'])->assertUnprocessable();
        $this->actingAs($other)->postJson('/meeting-quota/checkout', ['purchase_token' => $token])->assertUnprocessable();

        $this->actingAs($student);
        $pack->update(['price' => 3100]);
        $this->post('/meeting-quota/checkout', ['purchase_token' => $token])
            ->assertRedirect('/meeting-quota/checkout')->assertSessionHas('error', '面談パックの内容が変更されました。最新情報で選び直してください。');
        $pack->update(['price' => 3000, 'meeting_count' => 2]);
        $this->post('/meeting-quota/checkout', ['purchase_token' => $token])
            ->assertRedirect('/meeting-quota/checkout')->assertSessionHas('error');
        $pack->update(['meeting_count' => 3, 'status' => 'archived']);
        $this->post('/meeting-quota/checkout', ['purchase_token' => $token])
            ->assertRedirect('/meeting-quota/checkout')->assertSessionHas('error', 'この面談パックは購入できません。');
        $this->assertDatabaseCount('payments', 0);
    }

    #[Group('external-api')]
    #[Group('stripe')]
    public function test_resume_after_unknown_result_keeps_the_operation_and_reads_case_specific_results(): void
    {
        $student = $this->student();
        $pack = MeetingPack::factory()->published()->withPrice(3000)->withCount(3)->create();
        $client = $this->mock(StripeCheckoutClient::class);
        $client->shouldReceive('create')->once()->andThrow(new StripeCheckoutException('result_unknown'));
        $client->shouldReceive('create')->once()->andReturnUsing(function (array $args) {
            $this->assertSame(3000, $args['line_items'][0]['price_data']['unit_amount']);

            return PurchaseConcurrencyWorker::session('cs_resume');
        });
        $client->shouldReceive('retrieve')->twice()->with('cs_resume')->andReturn(
            Session::constructFrom(['livemode' => false, 'id' => 'cs_resume', 'payment_status' => 'paid']),
            Session::constructFrom(['livemode' => false, 'id' => 'cs_resume', 'status' => 'expired', 'payment_status' => 'unpaid']),
        );

        $this->actingAs($student);
        $token = $this->get('/meeting-quota/checkout')->viewData('tokens')[$pack->id];
        $reloaded = $this->get('/meeting-quota/checkout')->viewData('tokens')[$pack->id];
        $this->assertSame(Crypt::decryptString($token), Crypt::decryptString($reloaded));

        $this->post('/meeting-quota/checkout', ['purchase_token' => $token, 'amount' => 50])
            ->assertSessionHas('error');
        $payment = Payment::sole();
        $confirmation = route('meeting-quota.success', ['purchase' => $payment->id]);
        $this->get('/meeting-quota/checkout')->assertSee('購入状況を確認')->assertDontSee('このパックを購入');
        $page = $this->get($confirmation)->assertOk()->assertSee('決済確認中')->assertDontSee('お支払いが完了しました');
        $resume = $page->viewData('resumeToken');
        $this->assertSame(Crypt::decryptString($token), Crypt::decryptString($resume));
        $this->post('/meeting-quota/checkout', ['purchase_token' => $resume])->assertRedirect('https://checkout.stripe.com/c/pay/fixture');
        $this->post('/meeting-quota/checkout', ['purchase_token' => $resume])->assertRedirect($confirmation);
        $this->post('/meeting-quota/checkout', ['purchase_token' => $resume])->assertRedirect($confirmation)->assertSessionHas('error');

        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('meeting_quota_transactions', 0);
        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);

        $payment->update(['status' => PaymentStatus::Completed]);
        $newToken = $this->get('/meeting-quota/checkout')->viewData('tokens')[$pack->id];
        $this->assertNotSame(Crypt::decryptString($token), Crypt::decryptString($newToken));
    }

    public function test_only_the_owner_can_view_purchase_state_and_get_never_changes_quota(): void
    {
        $student = $this->student();
        $payment = Payment::factory()->for($student)->create([
            'stripe_checkout_session_id' => 'cs_owner',
            'pack_name' => '購入時の面談パック',
        ]);
        $sessionUrl = '/meeting-quota/success?session_id=cs_owner';
        $purchaseUrl = route('meeting-quota.success', ['purchase' => $payment->id]);
        $this->actingAs($this->student())->get($sessionUrl)->assertNotFound();
        $this->get($purchaseUrl)->assertNotFound();

        $this->actingAs($student)->get('/meeting-quota/success')->assertNotFound();
        $this->get($sessionUrl)->assertOk()->assertSee('決済確認中');
        foreach ([
            PaymentStatus::Completed->value => 'お支払いが完了しました',
            PaymentStatus::Failed->value => 'お支払いは完了しませんでした',
            PaymentStatus::Refunded->value => '返金済み',
        ] as $status => $heading) {
            $payment->update(['status' => $status]);
            $this->get($sessionUrl)->assertOk()->assertSee($heading)->assertSee('購入時の面談パック');
        }
        $this->assertDatabaseCount('meeting_quota_transactions', 0);
    }

    private function student(): User
    {
        $student = User::factory()->student()->inProgress()->create(['plan_started_at' => now()->subDay()]);
        Enrollment::factory()->for($student)->learning()->create();

        return $student;
    }
}
