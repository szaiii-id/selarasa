<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Stable SHA-256 fingerprint of a request payload.
 *
 * Keys are sorted recursively before encoding, so two payloads that differ
 * only in key order hash identically. Used to tell an idempotent retry apart
 * from a reuse of the same key with different data.
 */
final class RequestFingerprint
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public static function make(array $payload): string
    {
        return hash('sha256', json_encode(self::canonicalize($payload), JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private static function canonicalize(array $payload): array
    {
        ksort($payload);

        foreach ($payload as $key => $value) {
            if (is_array($value)) {
                $payload[$key] = self::canonicalize($value);
            }
        }

        return $payload;
    }
}
