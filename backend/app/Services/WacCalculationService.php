<?php

declare(strict_types=1);

namespace App\Services;

use App\DTOs\WacResult;
use App\Support\BcMath;
use InvalidArgumentException;

/**
 * Moving Weighted Average Cost.
 *
 * Formulas (PRD-SR-INV-001 6.2), with Q stock, V inventory value and W cost
 * per base unit:
 * - IN with old stock > 0:   Q = Q + Qin, V = V + Cin, W = round(V / Q, 4)
 * - IN with old stock <= 0:  Q = Q + Qin, W = round(Cin / Qin, 4), V = round(Q x W, 4)
 * - OUT / negative adjust:  W unchanged; if new Q > 0: dV = -round(Qout x W, 4);
 *                           if new Q = 0: V = 0 (absorbs rounding drift)
 * - positive adjustment:    W unchanged, dV = round(Qin x W, 4), V = V + dV
 *
 * Every step uses bcmath at an internal scale of 8, never floats.
 */
class WacCalculationService
{
    public const SCALE = BcMath::SCALE;

    /**
     * Compute the balance and valuation after a movement.
     *
     * @param  string  $stockQty  Stock before the movement.
     * @param  string  $inventoryValue  Inventory value before the movement.
     * @param  string  $wac  Cost per base unit before the movement.
     * @param  string  $qtyDelta  Signed quantity in base units.
     * @param  string  $costDelta  Net cost of the movement (inbound only).
     * @param  string|null  $kind  One of "in", "out", "adjust". Inferred from the
     *                             sign of the delta when omitted (positive = in,
     *                             negative = out).
     */
    public function calculate(
        string $stockQty,
        string $inventoryValue,
        string $wac,
        string $qtyDelta,
        string $costDelta,
        ?string $kind = null
    ): WacResult {
        $qty = BcMath::normalize($stockQty);
        $value = BcMath::normalize($inventoryValue);
        $unitCost = BcMath::normalize($wac);
        $delta = BcMath::normalize($qtyDelta);
        $cost = BcMath::normalize($costDelta);

        if (BcMath::isZero(BcMath::round($delta))) {
            throw new InvalidArgumentException(
                'Quantity delta rounds to zero at 4 decimal places; nothing would move.'
            );
        }

        $kind ??= bccomp($delta, '0', self::SCALE) < 0 ? 'out' : 'in';

        [$newValue, $newWac] = match ($kind) {
            'in' => $this->applyInbound($qty, $value, $delta, $cost),
            'out' => $this->applyOutbound($qty, $value, $unitCost, $delta),
            'adjust' => bccomp($delta, '0', self::SCALE) > 0
                ? $this->applyPositiveAdjustment($value, $unitCost, $delta)
                : $this->applyOutbound($qty, $value, $unitCost, $delta),
            default => throw new InvalidArgumentException("Unknown movement kind: '{$kind}'."),
        };

        $newQty = BcMath::round(bcadd($qty, $delta, self::SCALE));

        // A zero balance must never keep a residual value from rounding.
        if (BcMath::isZero($newQty)) {
            $newValue = '0';
        }

        return new WacResult(
            stockQty: $newQty,
            inventoryValue: BcMath::round($newValue),
            wacUnitCost: BcMath::round($newWac),
        );
    }

    /**
     * @return array{0: string, 1: string} [value, wac]
     */
    private function applyInbound(string $qty, string $value, string $delta, string $cost): array
    {
        if (bccomp($delta, '0', self::SCALE) <= 0) {
            throw new InvalidArgumentException('An inbound movement requires a positive quantity delta.');
        }

        $newQty = bcadd($qty, $delta, self::SCALE);

        if (bccomp($qty, '0', self::SCALE) > 0) {
            $newValue = bcadd($value, $cost, self::SCALE);
            $newWac = bcdiv($newValue, $newQty, self::SCALE);
        } else {
            $newWac = bcdiv($cost, $delta, self::SCALE);
            $newValue = bcmul($newQty, $newWac, self::SCALE);
        }

        return [$newValue, $newWac];
    }

    /**
     * @return array{0: string, 1: string} [value, wac]
     */
    private function applyOutbound(string $qty, string $value, string $wac, string $delta): array
    {
        $outQty = BcMath::abs($delta);
        $valueDelta = BcMath::negate(BcMath::round(bcmul($outQty, $wac, self::SCALE)));
        $newValue = bcadd($value, $valueDelta, self::SCALE);

        if (BcMath::isZero(BcMath::round(bcadd($qty, $delta, self::SCALE)))) {
            $newValue = '0';
        }

        return [$newValue, $wac];
    }

    /**
     * @return array{0: string, 1: string} [value, wac]
     */
    private function applyPositiveAdjustment(string $value, string $wac, string $delta): array
    {
        $valueDelta = BcMath::round(bcmul($delta, $wac, self::SCALE));

        return [bcadd($value, $valueDelta, self::SCALE), $wac];
    }
}
