<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\DTOs\Payment\CashRoundingResult;
use App\Models\OutletPaymentSetting;
use App\Support\BcMath;

/**
 * Cash rounding in minor units (sen), pure bcmath (PRD-SR-PAY-002 §6.2).
 *
 * Only the cash portion of a bill is rounded. `nearest_*` is half-up, and a
 * rounding that would take the amount to zero or below is cancelled.
 */
final class CashRoundingCalculator
{
    public function calculate(string $cashAmount, string $mode): CashRoundingResult
    {
        $cash = BcMath::round($cashAmount, BcMath::MONEY_SCALE);

        if ($mode === OutletPaymentSetting::ROUNDING_NONE || bccomp($cash, '0', BcMath::MONEY_SCALE) <= 0) {
            return new CashRoundingResult($cash, '0.00');
        }

        $stepSen = match ($mode) {
            OutletPaymentSetting::ROUNDING_NEAREST_100,
            OutletPaymentSetting::ROUNDING_DOWN_100 => '10000',
            OutletPaymentSetting::ROUNDING_NEAREST_500,
            OutletPaymentSetting::ROUNDING_DOWN_500 => '50000',
            default => null,
        };

        if ($stepSen === null) {
            return new CashRoundingResult($cash, '0.00');
        }

        $cashSen = bcmul($cash, '100', 0);
        $remainder = bcmod($cashSen, $stepSen);

        if (bccomp($remainder, '0', 0) === 0) {
            return new CashRoundingResult($cash, '0.00');
        }

        $delta = match (true) {
            str_starts_with($mode, 'down') => bcsub('0', $remainder, 0),
            bccomp(bcmul($remainder, '2', 0), $stepSen, 0) >= 0 => bcsub($stepSen, $remainder, 0),
            default => bcsub('0', $remainder, 0),
        };

        $roundedSen = bcadd($cashSen, $delta, 0);

        if (bccomp($roundedSen, '0', 0) <= 0) {
            return new CashRoundingResult($cash, '0.00');
        }

        return new CashRoundingResult(
            bcdiv($roundedSen, '100', BcMath::MONEY_SCALE),
            bcdiv($delta, '100', BcMath::MONEY_SCALE),
        );
    }
}
