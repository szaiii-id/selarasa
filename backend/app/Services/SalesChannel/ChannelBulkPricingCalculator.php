<?php

declare(strict_types=1);

namespace App\Services\SalesChannel;

use App\Support\BcMath;
use InvalidArgumentException;

/**
 * Applies a markup and an optional Rupiah step rounding to a channel price.
 *
 * All math runs at BcMath::SCALE and the result is always a 2-decimal money
 * string. Prices and markups are non-negative, so the result is too; a result
 * past the decimal(18,2) column limit is rejected instead of being stored.
 * Step rounding works on the non-negative amount: `up` is ceil, `down` is
 * floor and `nearest` rounds half away from zero.
 */
final class ChannelBulkPricingCalculator
{
    public const MARKUP_PERCENT = 'percent';

    public const MARKUP_NOMINAL = 'nominal';

    public const MARKUP_TYPES = [self::MARKUP_PERCENT, self::MARKUP_NOMINAL];

    public const ROUND_UP = 'up';

    public const ROUND_DOWN = 'down';

    public const ROUND_NEAREST = 'nearest';

    public const ROUNDING_MODES = [self::ROUND_UP, self::ROUND_DOWN, self::ROUND_NEAREST];

    /**
     * Largest value a decimal(18,2) price column accepts.
     */
    public const MAX_PRICE = '9999999999999999.99';

    /**
     * Upper bound of the Rupiah rounding step, shared with the request rule.
     */
    public const MAX_ROUNDING_STEP = 100000;

    public function apply(
        string $sourcePrice,
        string $markupType,
        string $markupValue,
        string $roundingStep = '0',
        string $roundingMode = self::ROUND_NEAREST,
    ): string {
        $sourcePrice = $this->assertMoney($sourcePrice, 'source price');
        $markupValue = $this->assertMoney($markupValue, 'markup value');
        $roundingStep = $this->assertStep($roundingStep);

        if (! in_array($markupType, self::MARKUP_TYPES, true)) {
            throw new InvalidArgumentException("Unknown markup type [{$markupType}].");
        }

        if (! in_array($roundingMode, self::ROUNDING_MODES, true)) {
            throw new InvalidArgumentException("Unknown rounding mode [{$roundingMode}].");
        }

        $marked = $markupType === self::MARKUP_PERCENT
            ? bcadd(
                $sourcePrice,
                bcdiv(bcmul($sourcePrice, $markupValue, BcMath::SCALE), '100', BcMath::SCALE),
                BcMath::SCALE,
            )
            : bcadd($sourcePrice, $markupValue, BcMath::SCALE);

        $rounded = BcMath::round(
            $roundingStep === '0' ? $marked : $this->roundToStep($marked, $roundingStep, $roundingMode),
            BcMath::MONEY_SCALE,
        );

        if (bccomp($rounded, self::MAX_PRICE, BcMath::MONEY_SCALE) > 0) {
            throw new InvalidArgumentException('The marked-up price exceeds the maximum stored price.');
        }

        return $rounded;
    }

    private function roundToStep(string $amount, string $step, string $mode): string
    {
        $quotient = bcdiv($amount, $step, BcMath::SCALE);

        $units = match ($mode) {
            self::ROUND_UP => $this->ceil($quotient),
            self::ROUND_DOWN => $this->floor($quotient),
            default => BcMath::round($quotient, 0),
        };

        return bcmul($units, $step, BcMath::SCALE);
    }

    private function ceil(string $value): string
    {
        [$integer, $fraction] = $this->split($value);

        return $fraction === '' ? $integer : bcadd($integer, '1', 0);
    }

    private function floor(string $value): string
    {
        return $this->split($value)[0];
    }

    /**
     * @return array{0: string, 1: string} [integer part, non-zero fraction or '']
     */
    private function split(string $value): array
    {
        [$integer, $fraction] = array_pad(explode('.', BcMath::normalize($value), 2), 2, '');

        return [$integer, trim($fraction, '0') === '' ? '' : $fraction];
    }

    private function assertMoney(string $value, string $label): string
    {
        $value = trim($value);

        if (preg_match('/^\d+(\.\d{1,2})?$/', $value) !== 1) {
            throw new InvalidArgumentException(
                "Invalid {$label} [{$value}]: expected a non-negative decimal with at most two decimals."
            );
        }

        return BcMath::round($value, BcMath::MONEY_SCALE);
    }

    private function assertStep(string $value): string
    {
        $value = trim($value);

        if (preg_match('/^\d+$/', $value) !== 1
            || bccomp($value, (string) self::MAX_ROUNDING_STEP, 0) > 0) {
            throw new InvalidArgumentException(
                'Invalid rounding step ['.$value.']: expected a Rupiah integer between 0 and '.self::MAX_ROUNDING_STEP.'.'
            );
        }

        return BcMath::normalize($value);
    }
}
