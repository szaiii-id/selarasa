<?php

declare(strict_types=1);

namespace App\Services\Dining;

use App\Models\ModifierOption;
use App\Models\OpenBill;
use App\Models\OpenBillItem;
use App\Models\OpenBillItemMaterial;
use App\Models\OutletIngredient;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Services\Order\OrderLineCostResolver;
use App\Support\BcMath;
use Illuminate\Support\Facades\DB;

/**
 * Material reservations for Open Bill (PRD-SR-OBL-001 C4).
 *
 * Reservations are snapshotted when a round is fired, against
 * outlet_ingredients.stock_qty (the per-outlet source of truth), and are
 * released only on void, cancel, force-cancel or settle - never on merge.
 */
final class DiningReservationService
{
    public function __construct(
        private readonly OrderLineCostResolver $lineCosts,
    ) {}

    /**
     * Material needs of one line at fire time (gross quantity, ascending id).
     *
     * @param  list<ModifierOption>  $modifierOptions
     * @return array<int, string>
     */
    public function resolveMaterials(ProductVariant $variant, array $modifierOptions): array
    {
        $variant->loadMissing('product');

        $recipe = $this->lineCosts->resolveRecipe(
            $variant,
            $modifierOptions,
            (string) $variant->product->stock_mode,
        );

        if ($recipe === null || $recipe->components === []) {
            return [];
        }

        $totals = [];

        foreach ($recipe->components as $component) {
            $totals[$component->rawMaterialId] = bcadd(
                $totals[$component->rawMaterialId] ?? '0',
                $component->grossQtyBase,
                BcMath::SCALE,
            );
        }

        ksort($totals, SORT_NUMERIC);

        $rounded = [];

        foreach ($totals as $materialId => $quantity) {
            $value = BcMath::round($quantity, 4);

            if (! BcMath::isZero($value)) {
                $rounded[(int) $materialId] = $value;
            }
        }

        return $rounded;
    }

    /**
     * Soft-check: available = outlet stock - active reservations.
     *
     * Locks raw_materials (id ASC) then outlet_ingredients, exactly like
     * OrderCheckoutService::deductStock().
     *
     * @param  array<int, string>  $required
     *
     * @throws OpenBillInsufficientStockException
     */
    public function assertAvailable(int $outletId, array $required): void
    {
        if ($required === []) {
            return;
        }

        $materialIds = array_keys($required);
        sort($materialIds, SORT_NUMERIC);

        RawMaterial::query()->whereIn('id', $materialIds)->orderBy('id')->lockForUpdate()->get();
        OutletIngredient::query()
            ->where('outlet_id', $outletId)
            ->whereIn('raw_material_id', $materialIds)
            ->lockForUpdate()
            ->get();

        $balances = OutletIngredient::query()
            ->where('outlet_id', $outletId)
            ->whereIn('raw_material_id', $materialIds)
            ->pluck('stock_qty', 'raw_material_id');

        $reserved = DB::table('open_bill_item_materials')
            ->where('outlet_id', $outletId)
            ->whereIn('raw_material_id', $materialIds)
            ->whereNull('released_at')
            ->groupBy('raw_material_id')
            ->selectRaw('raw_material_id, COALESCE(SUM(reserved_qty), 0) as total')
            ->pluck('total', 'raw_material_id');

        $names = RawMaterial::query()
            ->withTrashed()
            ->whereIn('id', $materialIds)
            ->pluck('name', 'id');

        $shortages = [];

        foreach ($required as $materialId => $quantity) {
            $stock = (string) ($balances[$materialId] ?? '0');
            $available = bcsub($stock, (string) ($reserved[$materialId] ?? '0'), BcMath::SCALE);

            if (bccomp($available, $quantity, BcMath::SCALE) < 0) {
                $shortages[] = [
                    'raw_material_id' => (int) $materialId,
                    'raw_material_name' => (string) ($names[$materialId] ?? ''),
                    'available_qty' => BcMath::round($available, 4),
                    'required_qty' => $quantity,
                ];
            }
        }

        if ($shortages !== []) {
            throw OpenBillInsufficientStockException::make($shortages);
        }
    }

    /**
     * Persist the snapshot of one fired item.
     *
     * @param  array<int, string>  $materials
     */
    public function snapshot(OpenBillItem $item, int $outletId, array $materials): void
    {
        foreach ($materials as $materialId => $quantity) {
            $reservedQty = BcMath::round(
                bcmul($quantity, (string) (int) $item->quantity, BcMath::SCALE),
                4,
            );

            if (BcMath::isZero($reservedQty)) {
                continue;
            }

            OpenBillItemMaterial::query()->create([
                'open_bill_item_id' => $item->id,
                'outlet_id' => $outletId,
                'raw_material_id' => (int) $materialId,
                'reserved_qty' => $reservedQty,
                'released_at' => null,
                'release_reason' => null,
            ]);
        }
    }

    public function releaseForItems(iterable $itemIds, string $reason): void
    {
        $ids = [];

        foreach ($itemIds as $id) {
            $ids[] = (int) $id;
        }

        if ($ids === []) {
            return;
        }

        $rows = OpenBillItemMaterial::query()
            ->whereIn('open_bill_item_id', $ids)
            ->whereNull('released_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($rows as $row) {
            $row->update(['released_at' => now(), 'release_reason' => $reason]);
        }
    }

    public function releaseForBill(OpenBill $bill, string $reason): void
    {
        $this->releaseForItems(
            OpenBillItem::query()->where('open_bill_id', $bill->id)->pluck('id'),
            $reason,
        );
    }
}
