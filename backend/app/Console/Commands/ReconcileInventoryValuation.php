<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\OutletIngredient;
use App\Support\BcMath;
use Illuminate\Console\Command;

/**
 * Detects drift between the stored valuation and the Moving WAC:
 * inventory_value should equal stock_qty x wac_unit_cost.
 *
 * The WAC is persisted rounded to 4 decimals while the value keeps the exact
 * accumulated amount, so the product can differ by up to half a unit of the
 * last WAC decimal per base unit. A mismatch is only reported outside that
 * rounding tolerance.
 *
 * A zero balance is skipped: its WAC is not meaningful because the value is
 * forced to 0 when stock drains.
 */
class ReconcileInventoryValuation extends Command
{
    protected $signature = 'inventory:reconcile-valuation
                            {--outlet= : Limit the check to one outlet (ID or code)}';

    protected $description = 'Check that inventory_value matches stock_qty x wac_unit_cost within rounding tolerance for every outlet balance';

    public function handle(): int
    {
        $query = OutletIngredient::query()->with(['outlet', 'rawMaterial']);

        $outlet = $this->option('outlet');

        if ($outlet !== null && $outlet !== '') {
            $query->whereHas('outlet', function ($outletQuery) use ($outlet): void {
                $outletQuery->where('code', $outlet)->orWhere('id', (int) $outlet);
            });
        }

        $checked = 0;
        $mismatches = 0;
        $rows = [];

        foreach ($query->orderBy('id')->lazyById(500) as $balance) {
            $stock = (string) $balance->stock_qty;

            if (BcMath::isZero($stock)) {
                continue;
            }

            $checked++;

            $expected = BcMath::round(
                bcmul($stock, (string) $balance->wac_unit_cost, BcMath::SCALE)
            );
            $stored = BcMath::round((string) $balance->inventory_value);
            $diff = BcMath::round(bcsub($stored, $expected, BcMath::SCALE));

            // wac_unit_cost is stored at 4dp, so the product may legitimately
            // be off by 0.00005 per base unit (at least one unit of slack).
            $tolerance = bcmul(
                '0.00005',
                bccomp($stock, '1', BcMath::STORAGE_SCALE) > 0 ? $stock : '1',
                BcMath::SCALE
            );

            if (bccomp(BcMath::abs($diff), $tolerance, BcMath::SCALE) <= 0) {
                continue;
            }

            $mismatches++;

            $rows[] = [
                $balance->outlet->code,
                $balance->rawMaterial->sku,
                $stock,
                (string) $balance->wac_unit_cost,
                $stored,
                $expected,
                $diff,
            ];
        }

        if ($checked === 0) {
            $this->info('No outlet balance with stock > 0 to check.');

            return self::SUCCESS;
        }

        if ($mismatches === 0) {
            $this->info("Inventory valuation is consistent ({$checked} balance(s) checked).");

            return self::SUCCESS;
        }

        $this->table(
            ['Outlet', 'Material', 'Stock', 'WAC', 'Stored value', 'Expected value', 'Diff'],
            $rows
        );

        $this->error("Found {$mismatches} valuation mismatch(es) out of {$checked} checked balance(s).");

        return self::FAILURE;
    }
}
