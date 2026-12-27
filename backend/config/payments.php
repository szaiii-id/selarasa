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
            'snap_base_url' => env('PAYMENT_MIDTRANS_SNAP_BASE_URL', 'https://app.sandbox.midtrans.com'),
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
            // Midtrans separates webhook signature verification from API auth
            // since 28 Oct 2026. Server-key fallback is disabled by default and
            // only allowed when this explicit emergency flag is enabled.
            'signature_secret_key' => env('PAYMENT_MIDTRANS_SIGNATURE_SECRET_KEY'),
            'signature_secret_key_previous' => env('PAYMENT_MIDTRANS_SIGNATURE_SECRET_KEY_PREVIOUS'),
            'signature_secret_key_previous_expires_at' => env('PAYMENT_MIDTRANS_SIGNATURE_SECRET_KEY_PREVIOUS_EXPIRES_AT'),
            'allow_server_key_signature_fallback' => (bool) env('PAYMENT_MIDTRANS_ALLOW_SERVER_KEY_SIGNATURE_FALLBACK', false),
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

    'channels' => [
        'va_enabled' => (bool) env('PAYMENT_VA_ENABLED', false),
        'va_banks' => array_values(array_filter(array_map(
            static fn (string $value): string => strtolower(trim($value)),
            explode(',', (string) env('PAYMENT_VA_BANKS', 'bca,bni,bri,permata,mandiri')),
        ))),
        'va_expiry_minutes' => max(1, (int) env('PAYMENT_VA_EXPIRY_MINUTES', 1440)),
        'ewallet_enabled' => (bool) env('PAYMENT_EWALLET_ENABLED', false),
        'ewallet_providers' => array_values(array_filter(array_map(
            static fn (string $value): string => strtolower(trim($value)),
            explode(',', (string) env('PAYMENT_EWALLET_PROVIDERS', 'gopay,shopeepay')),
        ))),
        'ewallet_expiry_minutes' => max(1, (int) env('PAYMENT_EWALLET_EXPIRY_MINUTES', 15)),
        'card_3ds_enabled' => (bool) env('PAYMENT_CARD_3DS_ENABLED', false),
        'card_expiry_minutes' => max(1, (int) env('PAYMENT_CARD_EXPIRY_MINUTES', 60)),
        'link_public_base_url' => env('PAYMENT_LINK_PUBLIC_BASE_URL') ?: env('FRONTEND_POS_URL', env('APP_URL', 'http://localhost')),
        'link_default_ttl_minutes' => max(1, (int) env('PAYMENT_LINK_DEFAULT_TTL_MINUTES', 1440)),
        'allowed_redirect_hosts' => array_values(array_filter(array_map(
            static fn (string $value): string => strtolower(trim($value)),
            explode(',', (string) env('PAYMENT_ALLOWED_REDIRECT_HOSTS', 'app.sandbox.midtrans.com,app.midtrans.com,api.sandbox.midtrans.com,api.midtrans.com,simulator.sandbox.midtrans.com')),
        ))),
        'allowed_deeplink_schemes' => array_values(array_filter(array_map(
            static fn (string $value): string => strtolower(trim($value)),
            explode(',', (string) env('PAYMENT_ALLOWED_DEEPLINK_SCHEMES', 'https,gojek,shopeeid')),
        ))),
    ],

];
