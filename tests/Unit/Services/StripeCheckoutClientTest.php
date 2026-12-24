<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Exceptions\MeetingQuota\StripeCheckoutException;
use App\Services\StripeCheckoutClient;
use PHPUnit\Framework\Attributes\Group;
use Stripe\ApiRequestor;
use Stripe\HttpClient\CurlClient;
use Stripe\Util\ApiVersion;
use Tests\TestCase;

#[Group('external-api')]
#[Group('stripe')]
class StripeCheckoutClientTest extends TestCase
{
    public function test_installed_sdk_receives_the_timeouts_and_idempotency_key_without_network_retries(): void
    {
        config(['stripe.mode' => 'test', 'stripe.secret_key' => 'sk_test_fixture']);
        $previousTransport = ApiRequestor::httpClient();
        $transport = new class extends CurlClient
        {
            public array $requestDetails = [];

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                $this->requestDetails = [
                    $method,
                    $absUrl,
                    $this->getConnectTimeout(),
                    $this->getTimeout(),
                    $maxNetworkRetries,
                    in_array('Idempotency-Key: operation-test', $headers, true),
                    in_array('Stripe-Version: '.ApiVersion::CURRENT, $headers, true),
                ];

                return ['{"object":"checkout.session","id":"cs_test_fixture"}', 200, []];
            }
        };

        $session = (new StripeCheckoutClient($transport))->create(['mode' => 'payment'], 'operation-test');

        $this->assertSame('cs_test_fixture', $session->id);
        $this->assertSame(['post', 'https://api.stripe.com/v1/checkout/sessions', 3, 8, 0, true, true], $transport->requestDetails);
        $this->assertSame($previousTransport, ApiRequestor::httpClient());
    }

    public function test_missing_configuration_fails_before_the_sdk_can_send_a_request(): void
    {
        config(['stripe.secret_key' => null]);
        $transport = $this->mock(CurlClient::class);
        $transport->shouldNotReceive('request');

        try {
            (new StripeCheckoutClient($transport))->create([], 'operation-test');
        } catch (StripeCheckoutException $exception) {
            $this->assertSame('configuration', $exception->reason);

            return;
        }

        $this->fail('Expected Stripe configuration to be rejected.');
    }

    public function test_mode_mismatch_and_invalid_mode_never_reach_the_transport(): void
    {
        $transport = $this->mock(CurlClient::class);
        $transport->shouldNotReceive('request');
        $client = new StripeCheckoutClient($transport);

        foreach ([
            ['test', 'sk_live_fixture'],
            ['live', 'rk_test_fixture'],
            ['sandbox', 'sk_test_fixture'],
        ] as [$mode, $key]) {
            config(['stripe.mode' => $mode, 'stripe.secret_key' => $key]);
            try {
                $client->create([], 'operation-test');
                $this->fail('Expected Stripe configuration to be rejected.');
            } catch (StripeCheckoutException $exception) {
                $this->assertSame('configuration', $exception->reason);
            }
        }
    }

    public function test_only_the_known_ui_mode_validation_error_proves_creation_did_not_execute(): void
    {
        config(['stripe.mode' => 'test', 'stripe.secret_key' => 'sk_test_fixture']);
        $transport = new class extends CurlClient
        {
            public string $errorCode;

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                return [json_encode(['error' => [
                    'type' => 'invalid_request_error',
                    'message' => 'Validation fixture',
                    'param' => 'ui_mode',
                    'code' => $this->errorCode,
                ]], JSON_THROW_ON_ERROR), 400, []];
            }
        };
        $client = new StripeCheckoutClient($transport);

        foreach (['parameter_invalid_enum' => true, 'parameter_invalid_string' => false] as $code => $isDefinitive) {
            $transport->errorCode = $code;

            try {
                $client->create([], 'operation-test');
                $this->fail('Expected the SDK to return a validation error.');
            } catch (StripeCheckoutException $exception) {
                $this->assertSame('request_rejected', $exception->reason);
                $this->assertSame($isDefinitive, $exception->creationRejectedBeforeExecution);
            }
        }
    }
}
