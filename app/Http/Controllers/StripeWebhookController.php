<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\StripeWebhookResult;
use App\UseCases\MeetingQuota\HandleStripeWebhookAction;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class StripeWebhookController extends Controller
{
    public function __invoke(Request $request, HandleStripeWebhookAction $handle): Response
    {
        $result = $handle($request->getContent(), $request->header('Stripe-Signature'));

        return response('', match ($result) {
            StripeWebhookResult::InvalidSignature, StripeWebhookResult::InvalidPayload => 400,
            StripeWebhookResult::RetryableFailure => 503,
            default => 200,
        });
    }
}
