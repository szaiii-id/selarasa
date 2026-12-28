<?php

declare(strict_types=1);

return [
    'enabled' => (bool) env('SELF_ORDER_ENABLED', false),
    'public_base_url' => env('SELF_ORDER_PUBLIC_BASE_URL', env('FRONTEND_POS_URL', env('APP_URL', 'http://localhost'))),
    'tracking_hmac_key' => env('SELF_ORDER_TRACKING_HMAC_KEY'),
    'max_pending_per_table' => 3,
    'max_items_per_request' => 30,
    'request_ttl_minutes' => 30,
    'scan_throttle_seconds' => 60,
];
