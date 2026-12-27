<?php

declare(strict_types=1);

namespace App\Services\Report;

use App\DTOs\Recipe\ResolvedRecipe;
use App\DTOs\Report\ReportDateRange;
use App\Models\ModifierOption;
use App\Models\Outlet;
use App\Models\ProductVariant;
use App\Services\Recipe\RecipeResolverService;
use App\Support\BcMath;
use App\Support\ReportMath;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Theoretical (BOM) vs actual inventory usage variance (PRD-SR-REP-002 v1.1).
 *
 * Theoretical usage resolves the CURRENT recipe of every completed order
 * line (base recipe + modifier rules in the same REMOVE -> SCALE -> REPLACE
 * -> ADD order as SALE_OUT; gross_qty_base already applies yield once).
 * Because order_items do not store a recipe revision, this report is explicit
 * about `bom_source = current_recipe`.
 *
 * Actual usage is classified from stock_movements:
 *   S = sale consumption (SALE_OUT / SALE_REVERSAL / REVERSAL of SALE_OUT)
 *   E = waste consumption (WASTE_OUT / REVERSAL of WASTE_OUT)
 *   O = other consumption (manual out, adjustments, other reversals)
 *   A = S + E + O = opening + net_in - closing
 *   V = A - T; unexplained variance U = V - E.
 */
final class BomVarianceReportService
{
    public const BOM_SOURCE_CURRENT_RECIPE = 'current_recipe';

    public function __construct(
        private readonly RecipeResolverService $recipes,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function variance(ReportDateRange $range, Outlet $outlet, array $filters, bool $withValues): array
    {
        $outletId = (int) $outlet->id;
        $anchorCount = (int) DB::table('stock_opnames')
            ->where('outlet_id', $outletId)
            ->where('status', 'posted')
            ->where('posted_at', '>=', $range->startUtc)
            ->where('posted_at', '<', $range->endUtc)
            ->count();

        $rows = $this->rows($range, $outletId, $filters, $withValues, $anchorCount > 0);
        $rows = $this->sortRows($rows, (string) ($filters['sort'] ?? 'name_asc'));

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 15)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $total = count($rows);
        $data = array_slice($rows, ($page - 1) * $perPage, $perPage);

        $totals = $this->totals($rows, $withValues);

        return [
            'period' => $range->toArray(),
            'bom_source' => self::BOM_SOURCE_CURRENT_RECIPE,
            'anchor_status' => $anchorCount > 0 ? 'anchored' : 'book_only',
            'anchor' => ['posted_opname_count' => $anchorCount],
            'data' => $data,
            'totals' => $totals,
            'meta' => [
                'current_page' => $page,
                'last_page' => $total === 0 ? 1 : (int) ceil($total / $perPage),
                'per_page' => $perPage,
                'total' => $total,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{count: int, headers: list<string>, rows: \Generator<int, array<string, string>>, text_columns: list<string>}
     */
    public function export(ReportDateRange $range, Outlet $outlet, array $filters, bool $withValues): array
    {
        $outletId = (int) $outlet->id;
        $anchorCount = (int) DB::table('stock_opnames')
            ->where('outlet_id', $outletId)
            ->where('status', 'posted')
            ->where('posted_at', '>=', $range->startUtc)
            ->where('posted_at', '<', $range->endUtc)
            ->count();

        $rows = $this->sortRows(
            $this->rows($range, $outletId, $filters, $withValues, $anchorCount > 0),
            (string) ($filters['sort'] ?? 'name_asc'),
        );

        $headers = [
            'raw_material_id', 'sku', 'name', 'category_id', 'category_name', 'base_unit_code',
            'opening_qty', 'inbound_qty', 'closing_qty',
            'sale_usage_qty', 'waste_usage_qty', 'other_usage_qty',
            'actual_usage_qty', 'theoretical_qty', 'variance_qty', 'variance_percent',
            'unexplained_variance_qty',
        ];

        if ($withValues) {
            $headers = [
                ...$headers,
                'wac_unit_cost', 'theoretical_value', 'actual_usage_value',
                'variance_value', 'unexplained_variance_value',
                'unvalued_movements_count', 'has_legacy_unvalued',
            ];
        }

        $count = count($rows);
        $exportRows = (static function () use ($rows, $headers): \Generator {
            foreach ($rows as $row) {
                $line = [];

                foreach ($headers as $header) {
                    $value = $row[$header] ?? '';
                    $line[$header] = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
                }

                yield $line;
            }
        })();

        return [
            'count' => $count,
            'headers' => $headers,
            'rows' => $exportRows,
            'text_columns' => ['sku', 'name', 'category_name', 'base_unit_code'],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    private function rows(
        ReportDateRange $range,
        int $outletId,
        array $filters,
        bool $withValues,
        bool $anchored,
    ): array {
        $anchorOnly = filter_var($filters['anchor_only'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $anchorMaterialIds = DB::table('stock_opnames as o')
            ->join('stock_opname_items as oi', 'oi.stock_opname_id', '=', 'o.id')
            ->where('o.outlet_id', $outletId)
            ->where('o.status', 'posted')
            ->where('o.posted_at', '>=', $range->startUtc)
            ->where('o.posted_at', '<', $range->endUtc)
            ->distinct()
            ->pluck('oi.raw_material_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        if ($anchorOnly && $anchorMaterialIds === []) {
            return [];
        }

        $theoretical = $this->theoreticalUsage($range, $outletId);
        $movements = $this->movementUsage($range, $outletId);

        $query = DB::table('raw_materials as rm')
            ->leftJoin('raw_material_categories as cat', 'cat.id', '=', 'rm.category_id')
            ->leftJoin('units as bu', 'bu.id', '=', 'rm.base_unit_id')
            ->leftJoin('outlet_ingredients as oi', function ($join) use ($outletId): void {
                $join->on('oi.raw_material_id', '=', 'rm.id')
                    ->where('oi.outlet_id', '=', $outletId);
            })
            ->selectRaw(
                'rm.id AS raw_material_id, rm.sku, rm.name, rm.category_id, cat.name AS category_name,
                 COALESCE(bu.code, rm.unit) AS base_unit_code, oi.wac_unit_cost, oi.needs_cost_baseline'
            );

        if (! empty($filters['category_id'])) {
            $query->where('rm.category_id', (int) $filters['category_id']);
        }

        if (! empty($filters['search'])) {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], (string) $filters['search']).'%';
            $query->where(function ($scope) use ($pattern): void {
                $scope->whereRaw("rm.name ILIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("rm.sku ILIKE ? ESCAPE '!'", [$pattern]);
            });
        }

        if ($anchorOnly) {
            $query->whereIn('rm.id', $anchorMaterialIds);
        }

        $result = [];

        foreach ($query->orderBy('rm.name')->orderBy('rm.id')->get() as $material) {
            $materialId = (int) $material->raw_material_id;
            $movement = $movements[$materialId] ?? [];

            $opening = BcMath::round((string) ($movement['opening_qty'] ?? '0'));
            $inbound = BcMath::round((string) ($movement['inbound_qty'] ?? '0'));
            $periodNet = BcMath::round((string) ($movement['period_net_qty'] ?? '0'));
            $closing = BcMath::round(bcadd($opening, $periodNet, BcMath::SCALE));
            $sale = BcMath::round(BcMath::negate((string) ($movement['sale_signed_qty'] ?? '0')));
            $waste = BcMath::round(BcMath::negate((string) ($movement['waste_signed_qty'] ?? '0')));
            $other = BcMath::round(BcMath::negate((string) ($movement['other_signed_qty'] ?? '0')));
            $actual = BcMath::round(bcadd(bcadd($sale, $waste, BcMath::SCALE), $other, BcMath::SCALE));
            $theoreticalQty = BcMath::round((string) ($theoretical[$materialId] ?? '0'));
            $variance = BcMath::round(bcsub($actual, $theoreticalQty, BcMath::SCALE));
            $variancePercent = BcMath::isZero($theoreticalQty)
                ? null
                : BcMath::round(
                    bcmul(bcdiv($variance, $theoreticalQty, BcMath::SCALE), '100', BcMath::SCALE),
                    BcMath::MONEY_SCALE,
                );
            $unexplained = BcMath::round(bcsub($variance, $waste, BcMath::SCALE));

            $row = [
                'raw_material_id' => $materialId,
                'sku' => (string) $material->sku,
                'name' => (string) $material->name,
                'category_id' => $material->category_id !== null ? (int) $material->category_id : null,
                'category_name' => $material->category_name,
                'base_unit_code' => $material->base_unit_code,
                'opening_qty' => $opening,
                'inbound_qty' => $inbound,
                'closing_qty' => $closing,
                'sale_usage_qty' => $sale,
                'waste_usage_qty' => $waste,
                'other_usage_qty' => $other,
                'actual_usage_qty' => $actual,
                'theoretical_qty' => $theoreticalQty,
                'variance_qty' => $variance,
                'variance_percent' => $variancePercent,
                'unexplained_variance_qty' => $unexplained,
                'is_anchored' => $anchored && in_array($materialId, $anchorMaterialIds, true),
            ];

            if ($withValues) {
                $wacRaw = $material->wac_unit_cost;
                $wacUsable = $wacRaw !== null
                    && ! (bool) $material->needs_cost_baseline
                    && bccomp(BcMath::normalize((string) $wacRaw), '0', BcMath::SCALE) > 0;
                $wac = $wacUsable ? BcMath::round((string) $wacRaw) : null;

                $usageCount = (int) ($movement['usage_movement_count'] ?? 0);
                $valuedCount = (int) ($movement['valued_usage_movements_count'] ?? 0);
                $unvaluedCount = (int) ($movement['unvalued_usage_movements_count'] ?? 0);

                $theoreticalValue = $wac === null
                    ? null
                    : BcMath::round(bcmul($theoreticalQty, $wac, BcMath::SCALE), BcMath::MONEY_SCALE);

                $actualValue = $usageCount === 0
                    ? '0.00'
                    : ($valuedCount === 0
                        ? null
                        : ReportMath::money(BcMath::negate((string) ($movement['valued_usage_value_delta'] ?? '0'))));

                $varianceValue = $theoreticalValue === null || $actualValue === null
                    ? null
                    : ReportMath::money(bcsub($actualValue, $theoreticalValue, BcMath::SCALE));

                $unexplainedValue = $wac === null
                    ? null
                    : BcMath::round(bcmul($unexplained, $wac, BcMath::SCALE), BcMath::MONEY_SCALE);

                $row = array_merge($row, [
                    'wac_unit_cost' => $wac,
                    'theoretical_value' => $theoreticalValue,
                    'actual_usage_value' => $actualValue,
                    'variance_value' => $varianceValue,
                    'unexplained_variance_value' => $unexplainedValue,
                    'unvalued_movements_count' => $unvaluedCount,
                    'has_legacy_unvalued' => $unvaluedCount > 0,
                ]);
            }

            $result[] = $row;
        }

        return $result;
    }

    /**
     * @return array<int, string>
     */
    private function theoreticalUsage(ReportDateRange $range, int $outletId): array
    {
        $rows = DB::table('orders as o')
            ->join('order_items as oi', 'oi.order_id', '=', 'o.id')
            ->leftJoin('order_item_modifiers as oim', 'oim.order_item_id', '=', 'oi.id')
            ->where('o.outlet_id', $outletId)
            ->where('o.status', 'completed')
            ->whereNotNull('o.completed_at')
            ->where('o.completed_at', '>=', $range->startUtc)
            ->where('o.completed_at', '<', $range->endUtc)
            ->whereNotNull('oi.product_variant_id')
            ->where('oi.is_equal_split_synthetic', false)
            ->selectRaw("'normal:' || oi.id as usage_row_key, oi.product_variant_id, oi.quantity, oim.modifier_option_id")
            ->get();

        $canonicalRows = DB::table('open_bills as parent')
            ->join('open_bills as last_share', function ($join): void {
                $join->on('last_share.equal_split_parent_bill_id', '=', 'parent.id')
                    ->whereColumn('last_share.equal_split_index', 'parent.equal_split_count');
            })
            ->join('orders as o', 'o.id', '=', 'last_share.settled_order_id')
            ->join('open_bill_items as oi', 'oi.open_bill_id', '=', 'parent.id')
            ->leftJoin('open_bill_item_modifiers as oim', 'oim.open_bill_item_id', '=', 'oi.id')
            ->where('parent.outlet_id', $outletId)
            ->where('parent.status', 'split')
            ->where('last_share.status', 'settled')
            ->where('o.status', 'completed')
            ->where('o.completed_at', '>=', $range->startUtc)
            ->where('o.completed_at', '<', $range->endUtc)
            ->where('oi.status', 'fired')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('open_bills as remaining')
                    ->whereColumn('remaining.equal_split_parent_bill_id', 'parent.id')
                    ->where('remaining.status', '<>', 'settled');
            })
            ->selectRaw("'canonical:' || oi.id as usage_row_key, oi.product_variant_id, oi.quantity, oim.modifier_option_id")
            ->get();

        $rows = $rows->concat($canonicalRows);

        /** @var array<string, array{variant_id: int, quantity: int, option_ids: array<int, int>}> $items */
        $items = [];

        foreach ($rows as $row) {
            $itemId = (string) $row->usage_row_key;

            if (! isset($items[$itemId])) {
                $items[$itemId] = [
                    'variant_id' => (int) $row->product_variant_id,
                    'quantity' => (int) $row->quantity,
                    'option_ids' => [],
                ];
            }

            if ($row->modifier_option_id !== null) {
                $items[$itemId]['option_ids'][] = (int) $row->modifier_option_id;
            }
        }

        $totals = [];
        $resolved = [];

        foreach ($items as $item) {
            $optionIds = array_values(array_unique($item['option_ids']));
            sort($optionIds, SORT_NUMERIC);
            $cacheKey = $item['variant_id'].'|'.implode(',', $optionIds);

            if (! array_key_exists($cacheKey, $resolved)) {
                $resolved[$cacheKey] = $this->resolveVariantRecipe($item['variant_id'], $optionIds);
            }

            $recipe = $resolved[$cacheKey];

            if ($recipe === null) {
                continue;
            }

            foreach ($recipe->components as $component) {
                $qty = bcmul($component->grossQtyBase, (string) $item['quantity'], BcMath::SCALE);
                $totals[$component->rawMaterialId] = bcadd(
                    $totals[$component->rawMaterialId] ?? '0',
                    $qty,
                    BcMath::SCALE,
                );
            }
        }

        return array_map(
            static fn (string $qty): string => BcMath::round($qty),
            $totals,
        );
    }

    /**
     * @param  list<int>  $optionIds
     */
    private function resolveVariantRecipe(int $variantId, array $optionIds): ?ResolvedRecipe
    {
        $variant = ProductVariant::withTrashed()->find($variantId);

        if (! $variant instanceof ProductVariant) {
            return null;
        }

        try {
            if ($optionIds === []) {
                return $this->recipes->resolve($variant);
            }

            $options = ModifierOption::query()->whereIn('id', $optionIds)->orderBy('id')->get();

            return $this->recipes->resolveWithModifiers($variant, $options);
        } catch (Throwable) {
            // The report is read-only: an unresolvable variant/recipe cannot
            // contribute theoretical usage and must not fail the whole report.
            return null;
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function movementUsage(ReportDateRange $range, int $outletId): array
    {
        $start = $range->startUtc->format('Y-m-d\TH:i:s.u\Z');
        $end = $range->endUtc->format('Y-m-d\TH:i:s.u\Z');
        $unvalued = "(sm.cost_source IS NULL OR sm.cost_source = 'legacy_unvalued'
            OR sm.value_delta IS NULL OR sm.unit_cost_snapshot IS NULL)";

        $rows = DB::table('stock_movements as sm')
            ->leftJoin('stock_movements as p', 'p.id', '=', 'sm.reference_movement_id')
            ->where('sm.outlet_id', $outletId)
            ->where('sm.created_at', '<', $range->endUtc)
            ->groupBy('sm.raw_material_id')
            ->selectRaw(
                "sm.raw_material_id,
                 COALESCE(SUM(CASE WHEN sm.created_at < ? THEN sm.qty_delta ELSE 0 END), 0) AS opening_qty,
                 COALESCE(SUM(CASE WHEN sm.created_at >= ? AND sm.created_at < ? THEN sm.qty_delta ELSE 0 END), 0) AS period_net_qty,
                 COALESCE(SUM(CASE WHEN sm.created_at >= ? AND sm.created_at < ? AND sm.movement_type IN ('IN', 'PURCHASE_IN', 'BONUS_IN', 'REFUND_RESTOCK', 'TRANSFER_IN', 'TRANSFER_RETURN', 'TRANSFER_OUT') THEN sm.qty_delta ELSE 0 END), 0) AS inbound_qty,
                 COALESCE(SUM(CASE WHEN sm.created_at >= ? AND sm.created_at < ? AND (sm.movement_type IN ('SALE_OUT', 'SALE_REVERSAL') OR (sm.movement_type = 'REVERSAL' AND p.movement_type = 'SALE_OUT')) THEN sm.qty_delta ELSE 0 END), 0) AS sale_signed_qty,
                 COALESCE(SUM(CASE WHEN sm.created_at >= ? AND sm.created_at < ? AND (sm.movement_type = 'WASTE_OUT' OR (sm.movement_type = 'REVERSAL' AND p.movement_type = 'WASTE_OUT')) THEN sm.qty_delta ELSE 0 END), 0) AS waste_signed_qty,
                 COALESCE(SUM(CASE WHEN sm.created_at >= ? AND sm.created_at < ? AND (sm.movement_type IN ('OUT', 'MANUAL_OUT', 'ADJUSTMENT', 'MANUAL_ADJUST') OR (sm.movement_type = 'REVERSAL' AND COALESCE(p.movement_type, '') NOT IN ('SALE_OUT', 'WASTE_OUT'))) THEN sm.qty_delta ELSE 0 END), 0) AS other_signed_qty,
                 COUNT(*) FILTER (WHERE sm.created_at >= ? AND sm.created_at < ? AND sm.movement_type NOT IN ('IN', 'PURCHASE_IN', 'BONUS_IN', 'REFUND_RESTOCK', 'TRANSFER_OUT', 'TRANSFER_IN', 'TRANSFER_RETURN')) AS usage_movement_count,
                 COUNT(*) FILTER (WHERE sm.created_at >= ? AND sm.created_at < ? AND sm.movement_type NOT IN ('IN', 'PURCHASE_IN', 'BONUS_IN', 'REFUND_RESTOCK', 'TRANSFER_OUT', 'TRANSFER_IN', 'TRANSFER_RETURN') AND {$unvalued}) AS unvalued_usage_movements_count,
                 COUNT(*) FILTER (WHERE sm.created_at >= ? AND sm.created_at < ? AND sm.movement_type NOT IN ('IN', 'PURCHASE_IN', 'BONUS_IN', 'REFUND_RESTOCK', 'TRANSFER_OUT', 'TRANSFER_IN', 'TRANSFER_RETURN') AND NOT ({$unvalued})) AS valued_usage_movements_count,
                 COALESCE(SUM(sm.value_delta) FILTER (WHERE sm.created_at >= ? AND sm.created_at < ? AND sm.movement_type NOT IN ('IN', 'PURCHASE_IN', 'BONUS_IN', 'REFUND_RESTOCK', 'TRANSFER_OUT', 'TRANSFER_IN', 'TRANSFER_RETURN') AND NOT ({$unvalued})), 0) AS valued_usage_value_delta",
                [
                    $start,
                    $start, $end,
                    $start, $end,
                    $start, $end,
                    $start, $end,
                    $start, $end,
                    $start, $end,
                    $start, $end,
                    $start, $end,
                    $start, $end,
                ],
            )
            ->get();

        $map = [];

        foreach ($rows as $row) {
            $map[(int) $row->raw_material_id] = (array) $row;
        }

        return $map;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function sortRows(array $rows, string $sort): array
    {
        usort($rows, static function (array $left, array $right) use ($sort): int {
            $byName = strcasecmp((string) $left['name'], (string) $right['name'])
                ?: ((int) $left['raw_material_id'] <=> (int) $right['raw_material_id']);

            return match ($sort) {
                'name_desc' => strcasecmp((string) $right['name'], (string) $left['name'])
                    ?: ((int) $right['raw_material_id'] <=> (int) $left['raw_material_id']),
                'variance_desc', 'variance_qty_desc' => bccomp((string) $right['variance_qty'], (string) $left['variance_qty'], BcMath::STORAGE_SCALE) ?: $byName,
                'variance_asc', 'variance_qty_asc' => bccomp((string) $left['variance_qty'], (string) $right['variance_qty'], BcMath::STORAGE_SCALE) ?: $byName,
                'actual_desc' => bccomp((string) $right['actual_usage_qty'], (string) $left['actual_usage_qty'], BcMath::STORAGE_SCALE) ?: $byName,
                'actual_asc' => bccomp((string) $left['actual_usage_qty'], (string) $right['actual_usage_qty'], BcMath::STORAGE_SCALE) ?: $byName,
                default => $byName,
            };
        });

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function totals(array $rows, bool $withValues): array
    {
        $totals = [
            'material_count' => count($rows),
            'opening_qty' => '0.0000',
            'inbound_qty' => '0.0000',
            'closing_qty' => '0.0000',
            'sale_usage_qty' => '0.0000',
            'waste_usage_qty' => '0.0000',
            'other_usage_qty' => '0.0000',
            'actual_usage_qty' => '0.0000',
            'theoretical_qty' => '0.0000',
            'variance_qty' => '0.0000',
            'unexplained_variance_qty' => '0.0000',
        ];

        if ($withValues) {
            $totals = array_merge($totals, [
                'theoretical_value' => '0.00',
                'actual_usage_value' => '0.00',
                'variance_value' => '0.00',
                'unexplained_variance_value' => '0.00',
                'unvalued_movements_count' => 0,
                'has_legacy_unvalued' => false,
            ]);
        }

        foreach ($rows as $row) {
            foreach (['opening_qty', 'inbound_qty', 'closing_qty', 'sale_usage_qty', 'waste_usage_qty', 'other_usage_qty', 'actual_usage_qty', 'theoretical_qty', 'variance_qty', 'unexplained_variance_qty'] as $key) {
                $totals[$key] = BcMath::round(bcadd((string) $totals[$key], (string) $row[$key], BcMath::SCALE));
            }

            if ($withValues) {
                foreach (['theoretical_value', 'actual_usage_value', 'variance_value', 'unexplained_variance_value'] as $key) {
                    if (($row[$key] ?? null) === null) {
                        $totals[$key] = null;
                    } elseif ($totals[$key] !== null) {
                        $totals[$key] = ReportMath::money(bcadd((string) $totals[$key], (string) $row[$key], BcMath::SCALE));
                    }
                }

                $totals['unvalued_movements_count'] += (int) $row['unvalued_movements_count'];
                $totals['has_legacy_unvalued'] = $totals['has_legacy_unvalued'] || (bool) $row['has_legacy_unvalued'];
            }
        }

        return $totals;
    }
}
