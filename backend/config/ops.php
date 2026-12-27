<?php

declare(strict_types=1);

return [

    'scheduler' => [
        'heartbeat_key' => 'ops:scheduler:last_heartbeat_at',
        'store' => env('OPS_SCHEDULER_HEARTBEAT_STORE'),
        'heartbeat_ttl_seconds' => (int) env('OPS_SCHEDULER_HEARTBEAT_TTL_SECONDS', 3600),
        'heartbeat_max_age_seconds' => (int) env('OPS_SCHEDULER_HEARTBEAT_MAX_AGE_SECONDS', 180),
        'heartbeat_url' => env('OPS_SCHEDULER_HEARTBEAT_URL'),
        'heartbeat_timeout_seconds' => (int) env('OPS_SCHEDULER_HEARTBEAT_TIMEOUT_SECONDS', 5),
    ],

    'queues' => [
        'priority' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('QUEUE_WORKER_QUEUES', 'webhooks,payments,default')),
        ))),
    ],

    'worker' => [
        'mode' => 'queue_work',
        'timeout_seconds' => (int) env('QUEUE_WORKER_TIMEOUT', 60),
        'retry_after_seconds' => (int) env('REDIS_QUEUE_RETRY_AFTER', 90),
        'stop_grace_period_seconds' => (int) env('QUEUE_WORKER_STOP_GRACE_SECONDS', 105),
    ],

    'payments' => [
        'default_profile' => 'midtrans_default',
        'midtrans_min_secret_length' => 32,
    ],

];
