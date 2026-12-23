<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Exact report arithmetic on bcmath strings (PRD-SR-REP-001 FR-REP-09).
 */
final class ReportMath
{
    /**
     * Percentage with 2 decimals, null when the denominator is zero.
     */
    public static function percent(string $numerator, string $denominator): ?string
    {
        if (BcMath::isZero($denominator)) {
            return null;
        }

        return BcMath::round(
            bcmul(bcdiv($numerator, $denominator, BcMath::SCALE), '100', BcMath::SCALE),
            BcMath::MONEY_SCALE,
        );
    }

    /**
     * Relative change against the previous period, null when previous is 0.
     */
    public static function delta(string $current, string $previous): ?string
    {
        if (BcMath::isZero($previous)) {
            return null;
        }

        $difference = bcsub($current, $previous, BcMath::SCALE);

        return BcMath::round(
            bcmul(bcdiv($difference, BcMath::abs($previous), BcMath::SCALE), '100', BcMath::SCALE),
            BcMath::MONEY_SCALE,
        );
    }

    /**
     * 2-decimal money string.
     */
    public static function money(string|int|float|null $value): string
    {
        return BcMath::round((string) ($value ?? '0'), BcMath::MONEY_SCALE);
    }

    /**
     * Integer count from a SQL aggregate.
     */
    public static function count(mixed $value): int
    {
        return (int) ($value ?? 0);
    }
}
