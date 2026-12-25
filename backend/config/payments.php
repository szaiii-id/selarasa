<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Payment Gateway Providers (PRD-SR-PAY-003)
    |--------------------------------------------------------------------------
    | Provider-level defaults used for webhook profile resolution. Credential
    | profiles below hold the per-merchant-account keys and are referenced by
    | payment_intents.credential_profile_key. Secrets live only in env/config.
    */
    'providers' => [
        'sandbox' => [
            'default_webhook_profile' => env('PAYMENT_SANDBOX_DEFAULT_WEBHOOK_PROFILE', 'sandbox_default'),
        ],
        'midtrans' => [
            'default_webhook_profile' => env('PAYMENT_MIDTRANS_DEFAULT_WEBHOOK_PROFILE'),
            'base_url' => env('PAYMENT_MIDTRANS_BASE_URL', 'https://api.sandbox.midtrans.com'),
            'is_production' => (bool) env('PAYMENT_MIDTRANS_IS_PRODUCTION', false),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Credential Profiles (Multi-Entitas / Multi-Akun Merchant)
    |--------------------------------------------------------------------------
    | Each profile key must declare the provider it belongs to. Values are
    | resolved from the environment only; never persist them in the database,
    | logs, payment_events, or API responses.
    */
    'profiles' => [
        'sandbox_default' => [
            'provider' => 'sandbox',
            'server_key' => env('PAYMENT_SANDBOX_SERVER_KEY'),
            'client_key' => env('PAYMENT_SANDBOX_CLIENT_KEY'),
            'webhook_secret' => env('PAYMENT_SANDBOX_WEBHOOK_SECRET'),
        ],
        'midtrans_default' => [
            'provider' => 'midtrans',
            'server_key' => env('PAYMENT_MIDTRANS_SERVER_KEY'),
            'client_key' => env('PAYMENT_MIDTRANS_CLIENT_KEY'),
            // Optional QRIS acquirer: gopay (default) or "airpay shopee".
            'acquirer' => env('PAYMENT_MIDTRANS_ACQUIRER'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Intent Expiry & Crash Recovery
    |--------------------------------------------------------------------------
    */
    'expiry' => [
        'grace_seconds' => 60,
    ],

    'refunds' => [
        'stale_requested_seconds' => 60,
        'processing_sla_hours' => (int) env('PAYMENT_REFUND_PROCESSING_SLA_HOURS', 24),
    ],

];
