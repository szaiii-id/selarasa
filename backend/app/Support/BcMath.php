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
            $value = self::expandScientificNotation($value);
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
     * Expand scientific notation with string math only.
     *
     * A `(float)` cast keeps ~15-17 significant digits, while SelaRasa stores
     * NUMERIC(18,2) money that must survive exactly. Input that is not a
     * scientific number is returned unchanged, so bcmath still validates it.
     */
    private static function expandScientificNotation(string $value): string
    {
        if (preg_match('/^([+-]?)(\d*)(?:\.(\d*))?[eE]([+-]?\d+)$/', $value, $matches) !== 1) {
            return $value;
        }

        $sign = $matches[1] === '-' ? '-' : '';
        $integer = $matches[2] !== '' ? $matches[2] : '0';
        $fraction = $matches[3];
        $exponent = (int) $matches[4];

        $digits = $integer.$fraction;
        $point = strlen($integer) + $exponent;

        if ($point <= 0) {
            $expanded = '0.'.str_repeat('0', -$point).$digits;
        } elseif ($point >= strlen($digits)) {
            $expanded = $digits.str_repeat('0', $point - strlen($digits));
        } else {
            $expanded = substr($digits, 0, $point).'.'.substr($digits, $point);
        }

        return $sign.$expanded;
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
