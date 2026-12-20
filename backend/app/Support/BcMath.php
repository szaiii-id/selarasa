<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Small bcmath helpers shared by the inventory services.
 *
 * All arithmetic keeps an internal scale of 8 and only rounds when a value is
 * stored (4 decimals for quantities and values, 2 for Rupiah nominals).
 */
final class BcMath
{
    public const SCALE = 8;

    public const STORAGE_SCALE = 4;

    public const MONEY_SCALE = 2;

    /**
     * Strip sign/leading/trailing zeros so values compare and render stably:
     * "001.5000" -> "1.5", "-0.0000" -> "0".
     */
    public static function normalize(string $value): string
    {
        $value = trim($value);

        if ($value === '') {
            return '0';
        }

        // Laravel's `numeric` rule accepts scientific notation; bcmath does not.
        if (stripos($value, 'e') !== false) {
            $value = number_format((float) $value, self::SCALE, '.', '');
        }

        $value = ltrim($value, '+');
        $negative = str_starts_with($value, '-');

        if ($negative) {
            $value = substr($value, 1);
        }

        if (! str_contains($value, '.')) {
            $value .= '.';
        }

        [$integer, $fraction] = explode('.', $value, 2);

        $integer = ltrim($integer, '0');
        $integer = $integer === '' ? '0' : $integer;
        $fraction = rtrim($fraction, '0');

        $normalized = $fraction === '' ? $integer : $integer.'.'.$fraction;

        return $negative && $normalized !== '0' ? '-'.$normalized : $normalized;
    }

    /**
     * Round half away from zero at the given scale.
     */
    public static function round(string $value, int $scale = self::STORAGE_SCALE): string
    {
        $value = self::normalize($value);
        $negative = str_starts_with($value, '-');
        $absolute = ltrim($value, '-');

        $half = '0.'.str_repeat('0', $scale).'5';
        $rounded = bcadd($absolute, $half, $scale);

        if ($negative && ! self::isZero($rounded)) {
            return '-'.$rounded;
        }

        return $rounded;
    }

    public static function isZero(string $value): bool
    {
        return bccomp(self::normalize($value), '0', self::SCALE) === 0;
    }

    public static function abs(string $value): string
    {
        return ltrim(self::normalize($value), '-');
    }

    public static function negate(string $value): string
    {
        $value = self::normalize($value);

        if (self::isZero($value)) {
            return '0';
        }

        return str_starts_with($value, '-') ? substr($value, 1) : '-'.$value;
    }
}
