<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MeetingQuota;

use App\Enums\PaymentStatus;
use App\Http\Middleware\VerifyCsrfToken;
use App\Models\Payment;
use App\Models\User;
use App\Services\MeetingQuotaService;
use App\Services\StripeCheckoutClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PurchaseConcurrencyWorker;
use Tests\TestCase;

class StripeWebhookHttpTest extends TestCase
{
    use RefreshDatabase;

    #[Group('external-api')]
    #[Group('stripe')]
    public function test_signature_and_csrf_middleware_are_connected_only_to_the_expected_requests(): void
    {
        $this->app->instance(VerifyCsrfToken::class, new class($this->app, $this->app['encrypter']) extends VerifyCsrfToken
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });
        config(['stripe.webhook_secret' => PurchaseConcurrencyWorker::SECRET, 'stripe.secret_key' => null, 'stripe.mode' => 'test']);

        $payment = $this->pendingPayment();
        [$body, $signature] = PurchaseConcurrencyWorker::notification($payment, 'evt_http', time(), 'cs_http');

        $this->sendWebhook($body, 'invalid')->assertStatus(400);
        $this->sendWebhook($body."\n", $signature)->assertStatus(400);
        $time = time();
        $invalidBody = '{broken';
        $this->sendWebhook($invalidBody, 't='.$time.',v1='.hash_hmac('sha256', $time.'.'.$invalidBody, PurchaseConcurrencyWorker::SECRET))
            ->assertStatus(400);
        $this->assertDatabaseCount('meeting_quota_transactions', 0);
        $this->sendWebhook($body, $signature)->assertOk();
        $this->sendWebhook($body, $signature)->assertOk();
        $this->assertDatabaseCount('meeting_quota_transactions', 1);
        $this->actingAs($payment->user)->get('/meeting-quota/success?session_id=cs_http')
            ->assertOk()->assertSee('お支払いが完了しました');
        $this->assertDatabaseCount('meeting_quota_transactions', 1);

        $this->actingAs(User::factory()->student()->inProgress()->create())
            ->post('/meeting-quota/checkout')->assertStatus(419);
    }

    #[Group('external-api')]
    #[Group('stripe')]
    public function test_missing_signature_header_rejects_a_payable_notification(): void
    {
        config(['stripe.webhook_secret' => PurchaseConcurrencyWorker::SECRET, 'stripe.mode' => 'test']);
        $checkout = $this->mock(StripeCheckoutClient::class);
        $checkout->shouldNotReceive('create');
        $checkout->shouldNotReceive('retrieve');

        $payment = $this->pendingPayment();
        $quota = app(MeetingQuotaService::class);
        $before = $quota->remaining($payment->user);
        [$body, $signature] = PurchaseConcurrencyWorker::notification($payment, 'evt_missing_signature', time(), 'cs_missing_signature');

        $this->call('POST', '/webhooks/stripe', server: ['CONTENT_TYPE' => 'application/json'], content: $body)
            ->assertStatus(400);
        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame($before, $quota->remaining($payment->user));
        $this->assertDatabaseMissing('meeting_quota_transactions', ['type' => 'purchased']);

        $this->sendWebhook($body, $signature)->assertOk();
        $this->assertSame(PaymentStatus::Completed, $payment->fresh()->status);
        $this->assertSame($before + $payment->quantity, $quota->remaining($payment->user));
    }

    #[Group('external-api')]
    #[Group('stripe')]
    public function test_unmatched_events_acknowledge_only_when_review_is_logged_and_missing_secret_retries(): void
    {
        config(['stripe.webhook_secret' => PurchaseConcurrencyWorker::SECRET, 'stripe.mode' => 'test']);
        $payment = Payment::factory()->create();
        $payment->checkout_parameters = ['client_reference_id' => $payment->id, 'metadata' => [
            'payment_id' => $payment->id, 'user_id' => $payment->user_id,
        ]];
        [$body, $signature] = PurchaseConcurrencyWorker::notification($payment, 'evt_missing', time(), 'cs_missing');
        $payment->delete();

        $this->sendWebhook($body, $signature)->assertOk();

        Log::shouldReceive('warning')->once()->andThrow(new \RuntimeException('test logging outage'));
        $this->sendWebhook($body, $signature)->assertStatus(503);

        Log::shouldReceive('warning')->once()->andThrow(new \RuntimeException('test logging outage'));
        config(['stripe.webhook_secret' => null]);
        $this->sendWebhook($body, $signature)->assertStatus(503);
        $this->assertDatabaseCount('meeting_quota_transactions', 0);
    }

    private function pendingPayment(): Payment
    {
        $payment = Payment::factory()->create();
        $payment->checkout_parameters = [
            'client_reference_id' => $payment->id,
            'metadata' => ['payment_id' => $payment->id, 'user_id' => $payment->user_id],
            'mode' => 'payment', 'payment_method_types' => ['card'],
            'line_items' => [['quantity' => 1, 'price_data' => ['currency' => 'jpy', 'unit_amount' => $payment->amount]]],
        ];
        $payment->save();

        return $payment;
    }

    private function sendWebhook(string $body, string $signature): TestResponse
    {
        return $this->call('POST', '/webhooks/stripe', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $signature,
        ], content: $body);
    }
}
