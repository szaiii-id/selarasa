<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Validation\ValidationException;

/**
 * Normalises and validates the mandatory Idempotency-Key header.
 *
 * Shared by checkout and void so both endpoints accept exactly the same key
 * format (UUID v4) and reject everything else with the same 422 field error.
 */
final class IdempotencyKey
{
    private const UUID_V4_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i';

    /**
     * @throws ValidationException
     */
    public static function normalize(string $key): string
    {
        $key = trim($key);

        if (preg_match(self::UUID_V4_PATTERN, $key) !== 1) {
            throw ValidationException::withMessages([
                'idempotency_key' => ['The Idempotency-Key header must be a valid UUID v4.'],
            ]);
        }

        return strtolower($key);
    }
}
