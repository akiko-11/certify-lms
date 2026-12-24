<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\MeetingQuota\StripeCheckoutException;
use Closure;
use Stripe\ApiRequestor;
use Stripe\Checkout\Session;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\AuthenticationException;
use Stripe\Exception\IdempotencyException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Exception\PermissionException;
use Stripe\Exception\UnexpectedValueException;
use Stripe\HttpClient\CurlClient;
use Stripe\StripeClient;

class StripeCheckoutClient
{
    public function __construct(private readonly CurlClient $transport = new CurlClient) {}

    public function create(array $parameters, string $idempotencyKey): Session
    {
        return $this->request(fn (StripeClient $client) => $client->checkout->sessions->create(
            $parameters,
            ['idempotency_key' => $idempotencyKey],
        ), creating: true);
    }

    public function retrieve(string $sessionId): Session
    {
        return $this->request(fn (StripeClient $client) => $client->checkout->sessions->retrieve($sessionId));
    }

    public static function expectedLiveMode(): bool
    {
        $mode = config('stripe.mode');
        $key = config('stripe.secret_key');
        if (! in_array($mode, ['test', 'live'], true) || ! is_string($key)
            || preg_match('/\A(?:sk|rk)_'.$mode.'_[A-Za-z0-9_]+\z/', $key) !== 1) {
            throw new StripeCheckoutException('configuration');
        }

        return $mode === 'live';
    }

    private function request(Closure $operation, bool $creating = false): Session
    {
        self::expectedLiveMode();
        $key = config('stripe.secret_key');
        $client = new StripeClient(['api_key' => $key, 'max_network_retries' => 0]);
        $this->transport->setConnectTimeout((int) config('stripe.connect_timeout'));
        $this->transport->setTimeout((int) config('stripe.timeout'));
        $previousTransport = ApiRequestor::httpClient();
        ApiRequestor::setHttpClient($this->transport);

        try {
            return $operation($client);
        } catch (ApiErrorException $exception) {
            $reason = match (true) {
                $exception instanceof AuthenticationException, $exception instanceof PermissionException => 'configuration',
                $exception->getStripeCode() === 'idempotency_key_in_use' => 'request_in_progress',
                $exception instanceof IdempotencyException => 'idempotency_conflict',
                $exception instanceof InvalidRequestException && $exception->getHttpStatus() === 400 => 'request_rejected',
                default => 'result_unknown',
            };

            // Stripe例外にはリクエスト・レスポンスの詳細が含まれるため、そのまま公開しない。
            $rejectedBeforeExecution = $creating
                && $reason === 'request_rejected'
                && $exception instanceof InvalidRequestException
                && $exception->getStripeCode() === 'parameter_invalid_enum'
                && $exception->getStripeParam() === 'ui_mode';

            throw new StripeCheckoutException($reason, $exception->getRequestId(), $rejectedBeforeExecution);
        } catch (UnexpectedValueException) {
            throw new StripeCheckoutException('result_unknown');
        } finally {
            ApiRequestor::setHttpClient($previousTransport);
        }
    }
}
