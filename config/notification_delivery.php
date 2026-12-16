<?php

declare(strict_types=1);

return [
    'tries' => 4,
    'backoff' => [30, 120, 300],
    'recipient_timeout' => 60,
    'parent_timeout' => 120,
    'smtp_timeout' => 20,
    'fanout_page_size' => 100,
];
