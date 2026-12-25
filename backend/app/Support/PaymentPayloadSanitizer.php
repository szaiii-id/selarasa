<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Removes provider secrets, signatures, tokens, QR strings and cardholder data
 * from raw provider payloads before persistence/logging (PRD-SR-PAY-003 §6.1).
 */
final class PaymentPayloadSanitizer
{
    private const MAX_DEPTH = 8;

    /**
     * @param  array<string|int, mixed>  $payload
     * @return array<string|int, mixed>
     */
    public static function sanitize(array $payload): array
    {
        return self::clean($payload, 0);
    }

    /**
     * @param  array<string|int, mixed>  $payload
     * @return array<string|int, mixed>
     */
    private static function clean(array $payload, int $depth): array
    {
        if ($depth > self::MAX_DEPTH) {
            return [];
        }

        $clean = [];

        foreach ($payload as $key => $value) {
            if (is_string($key) && self::isSensitiveKey($key)) {
                continue;
            }

            $clean[$key] = is_array($value)
                ? self::clean($value, $depth + 1)
                : $value;
        }

        return $clean;
    }

    private static function isSensitiveKey(string $key): bool
    {
        $normalized = str_replace('-', '_', strtolower($key));

        return in_array($normalized, [
            'signature',
            'signature_key',
            'x_sandbox_signature',
            'token',
            'access_token',
            'qr_string',
            'server_key',
            'client_key',
            'webhook_secret',
            'secret',
            'pan',
            'cvv',
            'cvc',
            'card_number',
            'expiry',
            'expiry_month',
            'expiry_year',
        ], true)
            || str_contains($normalized, 'signature')
            || str_contains($normalized, 'secret');
    }
}
