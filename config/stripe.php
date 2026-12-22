<?php

declare(strict_types=1);

return [
    'secret_key' => env('STRIPE_SECRET_KEY'),
    'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
    'mode' => env('STRIPE_MODE', 'test'),
    'connect_timeout' => 3,
    'timeout' => 8,
    'minimum_charge_jpy' => 50,
    'checkout_retry_minutes' => 60,
    'checkout_session_minutes' => 120,
];
