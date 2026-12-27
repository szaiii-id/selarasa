<?php

declare(strict_types=1);

namespace App\Services\Report;

use App\DTOs\Report\ReportDateRange;
use App\Models\Outlet;
use App\Models\RawMaterial;
use App\Support\BcMath;
use App\Support\ReportMath;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Read-only operational inventory queries (PRD-SR-REP-002).
 *
 * Every query filters outlet_id explicitly, uses the half-open UTC range from
 * ReportDateRangeResolver, and keeps all aggregation in PostgreSQL. Quantity
 * and valuation math stays as decimal strings via bcmath/ReportMath.
 */
final class InventoryReportQueryService
{
    public const EXPORT_LIMIT = 10000;

    public function __construct(
        private readonly InventoryReportProjector $projector,
    ) {}

    // ==========================================
    // SUMMARY
    // ==========================================

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function summary(ReportDateRange $range, Outlet $outlet, array $filters, bool $withValues): array
    {
        $outletId = (int) $outlet->id;
        $base = $this->summaryBaseQuery($range, $outletId, $filters);
        $perPage = $this->perPage($filters, 20);
        $page = $this->page($filters);

        $paginator = (clone $base)
            ->orderBy('rm.name')
            ->orderBy('rm.id')
            ->paginate($perPage, ['*'], 'page', $page);

        $totals = $this->projector->summaryTotals(
            $this->summaryTotalsQuery(clone $base),
            $withValues,
        );

        return [
            'period' => $range->toArray(),
            'data' => collect($paginator->items())
                ->map(fn (object $row): array => $this->projector->summaryRow($row, $withValues))
                ->all(),
            'meta' => $this->meta($paginator),
            'totals' => $totals,
            'summary' => $totals,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function summaryBaseQuery(ReportDateRange $range, int $outletId, array $filters): Builder
    {
        $unvalued = $this->unvaluedSql('sm');

        $opening = DB::table('stock_movements as sm')
            ->where('sm.outlet_id', $outletId)
            ->where('sm.created_at', '<', $range->startUtc)
            ->groupBy('sm.raw_material_id')
            ->selectRaw('sm.raw_material_id, COALESCE(SUM(sm.qty_delta), 0) AS opening_qty');

        $period = DB::table('stock_movements as sm')
            ->where('sm.outlet_id', $outletId)
            ->where('sm.created_at', '>=', $range->startUtc)
            ->where('sm.created_at', '<', $range->endUtc)
            ->groupBy('sm.raw_material_id')
            ->selectRaw(
                "sm.raw_material_id,
                 COUNT(*) AS movement_count,
                 COALESCE(SUM(CASE WHEN sm.movement_type IN ('IN','PURCHASE_IN','BONUS_IN','REFUND_RESTOCK') THEN sm.qty_delta ELSE 0 END), 0) AS inbound_qty,
                 COALESCE(SUM(CASE WHEN sm.movement_type = 'SALE_OUT' THEN sm.qty_delta ELSE 0 END), 0) AS sale_out_qty,
                 COALESCE(SUM(CASE WHEN sm.movement_type = 'WASTE_OUT' THEN sm.qty_delta ELSE 0 END), 0) AS waste_out_qty,
                 COALESCE(SUM(CASE WHEN sm.movement_type IN ('OUT','MANUAL_OUT') THEN sm.qty_delta ELSE 0 END), 0) AS manual_out_qty,
                 COALESCE(SUM(CASE WHEN sm.movement_type IN ('ADJUSTMENT','MANUAL_ADJUST') THEN sm.qty_delta ELSE 0 END), 0) AS adjustment_qty,
                 COALESCE(SUM(CASE WHEN sm.movement_type IN ('REVERSAL','SALE_REVERSAL') THEN sm.qty_delta ELSE 0 END), 0) AS reversal_qty,
                 COALESCE(SUM(sm.qty_delta), 0) AS net_change_qty,
                 COUNT(*) FILTER (WHERE {$unvalued}) AS unvalued_movements_count,
                 COUNT(*) FILTER (WHERE NOT ({$unvalued})) AS valued_movements_count,
                 COALESCE(SUM(sm.value_delta) FILTER (WHERE NOT ({$unvalued})), 0) AS valued_value_delta"
            );

        $openingLatest = DB::table('stock_movements as sm')
            ->where('sm.outlet_id', $outletId)
            ->where('sm.created_at', '<', $range->startUtc)
            ->selectRaw(
                "DISTINCT ON (sm.raw_material_id)
                 sm.raw_material_id,
                 sm.value_after,
                 CASE WHEN {$unvalued} THEN 1 ELSE 0 END AS is_unvalued"
            )
            ->orderByRaw('sm.raw_material_id')
            ->orderByDesc('sm.created_at')
            ->orderByDesc('sm.id');

        $closingLatest = DB::table('stock_movements as sm')
            ->where('sm.outlet_id', $outletId)
            ->where('sm.created_at', '<', $range->endUtc)
            ->selectRaw(
                "DISTINCT ON (sm.raw_material_id)
                 sm.raw_material_id,
                 sm.value_after,
                 CASE WHEN {$unvalued} THEN 1 ELSE 0 END AS is_unvalued"
            )
            ->orderByRaw('sm.raw_material_id')
            ->orderByDesc('sm.created_at')
            ->orderByDesc('sm.id');

        $query = DB::table('raw_materials as rm')
            ->leftJoin('outlet_ingredients as oi', function (JoinClause $join) use ($outletId): void {
                $join->on('oi.raw_material_id', '=', 'rm.id')
                    ->where('oi.outlet_id', '=', $outletId);
            })
            ->where(function (Builder $scope) use ($outletId): void {
                $scope->whereNotNull('oi.raw_material_id')
                    ->orWhereExists(function (Builder $movement) use ($outletId): void {
                        $movement->selectRaw('1')
                            ->from('stock_movements as smx')
                            ->whereColumn('smx.raw_material_id', 'rm.id')
                            ->where('smx.outlet_id', $outletId);
                    });
            })
            ->leftJoin('raw_material_categories as cat', 'cat.id', '=', 'rm.category_id')
            ->leftJoin('units as bu', 'bu.id', '=', 'rm.base_unit_id')
            ->leftJoinSub($opening, 'op', 'op.raw_material_id', '=', 'rm.id')
            ->leftJoinSub($period, 'pr', 'pr.raw_material_id', '=', 'rm.id')
            ->leftJoinSub($openingLatest, 'ol', 'ol.raw_material_id', '=', 'rm.id')
            ->leftJoinSub($closingLatest, 'cl', 'cl.raw_material_id', '=', 'rm.id');

        $query = $this->applyMaterialFilters($query, 'rm', 'cat', $filters);

        if (filter_var($filters['only_with_movements'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $query->whereNotNull('pr.raw_material_id');
        }

        return $query->selectRaw(
            'rm.id AS raw_material_id,
             rm.sku,
             rm.name,
             rm.category_id,
             cat.name AS category_name,
             COALESCE(bu.code, rm.unit) AS base_unit_code,
             COALESCE(op.opening_qty, 0) AS opening_qty,
             COALESCE(pr.inbound_qty, 0) AS inbound_qty,
             COALESCE(pr.sale_out_qty, 0) AS sale_out_qty,
             COALESCE(pr.waste_out_qty, 0) AS waste_out_qty,
             COALESCE(pr.manual_out_qty, 0) AS manual_out_qty,
             COALESCE(pr.adjustment_qty, 0) AS adjustment_qty,
             COALESCE(pr.reversal_qty, 0) AS reversal_qty,
             COALESCE(pr.net_change_qty, 0) AS net_change_qty,
             COALESCE(op.opening_qty, 0) + COALESCE(pr.net_change_qty, 0) AS closing_qty,
             COALESCE(pr.movement_count, 0) AS movement_count,
             COALESCE(pr.unvalued_movements_count, 0) AS unvalued_movements_count,
             COALESCE(pr.valued_movements_count, 0) AS valued_movements_count,
             CASE
               WHEN COALESCE(pr.movement_count, 0) = 0 THEN 0.00
               WHEN COALESCE(pr.valued_movements_count, 0) = 0 THEN NULL
               ELSE COALESCE(pr.valued_value_delta, 0)
             END AS value_delta,
             CASE
               WHEN ol.raw_material_id IS NULL THEN 0.00
               WHEN ol.is_unvalued = 1 OR ol.value_after IS NULL THEN NULL
               ELSE ol.value_after
             END AS opening_value,
             CASE
               WHEN cl.raw_material_id IS NULL THEN 0.00
               WHEN cl.is_unvalued = 1 OR cl.value_after IS NULL THEN NULL
               ELSE cl.value_after
             END AS closing_value,
             CASE
               WHEN ol.raw_material_id IS NOT NULL AND (ol.is_unvalued = 1 OR ol.value_after IS NULL) THEN 1
               ELSE 0
             END AS opening_unvalued,
             CASE
               WHEN cl.raw_material_id IS NOT NULL AND (cl.is_unvalued = 1 OR cl.value_after IS NULL) THEN 1
               ELSE 0
             END AS closing_unvalued'
        );
    }

    private function summaryTotalsQuery(Builder $base): object
    {
        return DB::query()
            ->fromSub($base, 's')
            ->selectRaw(
                'COUNT(*) AS material_count,
                 COALESCE(SUM(s.movement_count), 0) AS movement_count,
                 COALESCE(SUM(s.opening_qty), 0) AS opening_qty,
                 COALESCE(SUM(s.inbound_qty), 0) AS inbound_qty,
                 COALESCE(SUM(s.sale_out_qty), 0) AS sale_out_qty,
                 COALESCE(SUM(s.waste_out_qty), 0) AS waste_out_qty,
                 COALESCE(SUM(s.manual_out_qty), 0) AS manual_out_qty,
                 COALESCE(SUM(s.adjustment_qty), 0) AS adjustment_qty,
                 COALESCE(SUM(s.reversal_qty), 0) AS reversal_qty,
                 COALESCE(SUM(s.net_change_qty), 0) AS net_change_qty,
                 COALESCE(SUM(s.closing_qty), 0) AS closing_qty,
                 COALESCE(SUM(s.unvalued_movements_count), 0) AS unvalued_movements_count,
                 COALESCE(SUM(s.valued_movements_count), 0) AS valued_movements_count,
                 CASE
                   WHEN COALESCE(SUM(s.movement_count), 0) = 0 THEN 0.00
                   WHEN COALESCE(SUM(s.valued_movements_count), 0) = 0 THEN NULL
                   ELSE COALESCE(SUM(s.value_delta), 0)
                 END AS value_delta,
                 CASE
                   WHEN COALESCE(SUM(s.opening_unvalued), 0) > 0
                        AND COALESCE(SUM(CASE WHEN s.opening_value IS NOT NULL THEN 1 ELSE 0 END), 0) = 0
                     THEN NULL
                   ELSE COALESCE(SUM(s.opening_value), 0)
                 END AS opening_value,
                 CASE
                   WHEN COALESCE(SUM(s.closing_unvalued), 0) > 0
                        AND COALESCE(SUM(CASE WHEN s.closing_value IS NOT NULL THEN 1 ELSE 0 END), 0) = 0
                     THEN NULL
                   ELSE COALESCE(SUM(s.closing_value), 0)
                 END AS closing_value,
                 COALESCE(SUM(s.opening_unvalued), 0) AS opening_unvalued_count,
                 COALESCE(SUM(s.closing_unvalued), 0) AS closing_unvalued_count'
            )
            ->first();
    }

    // ==========================================
    // ADJUSTMENTS / OPNAME
    // ==========================================

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function adjustments(ReportDateRange $range, Outlet $outlet, array $filters, bool $withValues): array
    {
        $outletId = (int) $outlet->id;
        $base = $this->adjustmentBaseQuery($range, $outletId, $filters);
        $perPage = $this->perPage($filters, 15);
        $page = $this->page($filters);

        $paginator = $this->selectAdjustmentColumns(clone $base)
            ->orderByDesc('sm.created_at')
            ->orderByDesc('sm.id')
            ->paginate($perPage, ['*'], 'page', $page);

        $totals = $this->projector->adjustmentTotals(
            $this->adjustmentTotalsQuery(clone $base),
            $withValues,
        );

        return [
            'period' => $range->toArray(),
            'data' => collect($paginator->items())
                ->map(fn (object $row): array => $this->projector->adjustmentRow($row, $withValues, $range->timezone))
                ->all(),
            'meta' => $this->meta($paginator),
            'totals' => $totals,
            'summary' => $totals,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function adjustmentBaseQuery(ReportDateRange $range, int $outletId, array $filters): Builder
    {
        $query = DB::table('stock_movements as sm')
            ->join('raw_materials as rm', 'rm.id', '=', 'sm.raw_material_id')
            ->leftJoin('raw_material_categories as cat', 'cat.id', '=', 'rm.category_id')
            ->leftJoin('users as u', 'u.id', '=', 'sm.user_id')
            ->leftJoin('users as ap', 'ap.id', '=', 'sm.approved_by')
            ->leftJoin('stock_movements as rev', function (JoinClause $join): void {
                $join->on('rev.reference_movement_id', '=', 'sm.id')
                    ->on('rev.outlet_id', '=', 'sm.outlet_id')
                    ->whereIn('rev.movement_type', ['REVERSAL', 'SALE_REVERSAL']);
            })
            ->where('sm.outlet_id', $outletId)
            ->whereIn('sm.movement_type', ['ADJUSTMENT', 'MANUAL_ADJUST'])
            ->where('sm.created_at', '>=', $range->startUtc)
            ->where('sm.created_at', '<', $range->endUtc);

        $query = $this->applyMaterialFilters($query, 'rm', 'cat', $filters);

        if (! empty($filters['raw_material_id'])) {
            $query->where('sm.raw_material_id', (int) $filters['raw_material_id']);
        }

        $direction = (string) ($filters['direction'] ?? 'all');

        if ($direction === 'surplus') {
            $query->where('sm.qty_delta', '>', 0);
        } elseif ($direction === 'deficit') {
            $query->where('sm.qty_delta', '<', 0);
        }

        $includeReversed = array_key_exists('include_reversed', $filters)
            && $filters['include_reversed'] !== null
            && $filters['include_reversed'] !== ''
            ? filter_var($filters['include_reversed'], FILTER_VALIDATE_BOOLEAN)
            : true;

        if (! $includeReversed) {
            $query->whereNull('rev.id');
        }

        return $query;
    }

    private function selectAdjustmentColumns(Builder $query): Builder
    {
        return $query
            ->select([
                'sm.id',
                'sm.raw_material_id',
                'rm.sku',
                'rm.name as material_name',
                'rm.category_id',
                'cat.name as category_name',
                'sm.movement_type',
                'sm.balance_before',
                'sm.balance_after',
                'sm.qty_delta',
                'sm.reason',
                'sm.reference_id',
                'sm.created_at',
                'sm.unit_cost_snapshot',
                'sm.gross_total_cost',
                'sm.discount_amount',
                'sm.allocated_extra_cost',
                'sm.net_total_cost',
                'sm.value_before',
                'sm.value_delta',
                'sm.value_after',
                'sm.wac_before',
                'sm.wac_after',
                'sm.cost_source',
                'sm.cost_input_mode',
                'u.id as user_id',
                'u.name as user_name',
                'u.role as user_role',
                'ap.id as approver_id',
                'ap.name as approver_name',
                'rev.id as reversed_by_movement_id',
            ])
            ->selectRaw('CASE WHEN rev.id IS NULL THEN 0 ELSE 1 END AS is_reversed');
    }

    private function adjustmentTotalsQuery(Builder $base): object
    {
        $unvalued = $this->unvaluedSql('sm');

        return $base
            ->selectRaw(
                "COUNT(*) AS adjustment_count,
                 COALESCE(SUM(CASE WHEN sm.qty_delta > 0 THEN 1 ELSE 0 END), 0) AS surplus_count,
                 COALESCE(SUM(CASE WHEN sm.qty_delta < 0 THEN 1 ELSE 0 END), 0) AS deficit_count,
                 COALESCE(SUM(CASE WHEN sm.qty_delta > 0 THEN sm.qty_delta ELSE 0 END), 0) AS total_surplus_qty,
                 COALESCE(SUM(CASE WHEN sm.qty_delta < 0 THEN sm.qty_delta ELSE 0 END), 0) AS total_deficit_qty,
                 COALESCE(SUM(sm.qty_delta), 0) AS net_variance_qty,
                 COUNT(*) FILTER (WHERE {$unvalued}) AS unvalued_movements_count,
                 COUNT(*) FILTER (WHERE NOT ({$unvalued})) AS valued_movements_count,
                 COALESCE(SUM(sm.value_delta) FILTER (WHERE NOT ({$unvalued})), 0) AS valued_value_delta"
            )
            ->first();
    }

    // ==========================================
    // WASTE / SHRINKAGE
    // ==========================================

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function waste(ReportDateRange $range, Outlet $outlet, array $filters, bool $withValues): array
    {
        $outletId = (int) $outlet->id;
        $wasteBase = $this->wasteBaseQuery($range, $outletId, $filters);
        $saleBase = $this->wasteSaleBaseQuery($range, $outletId, $filters);
        $perPage = $this->perPage($filters, 15);
        $page = $this->page($filters);

        $wasteTotalsRaw = (clone $wasteBase)
            ->selectRaw($this->wasteAggregateSelect('w', 'rev'))
            ->first();
        $saleTotalsRaw = (clone $saleBase)
            ->selectRaw('COALESCE(SUM(GREATEST(ABS(s.qty_delta) - ABS(COALESCE(srev.qty_delta, 0)), 0)), 0) AS net_sale_out_qty')
            ->first();

        $kpiRaw = (object) array_merge(
            (array) $wasteTotalsRaw,
            ['net_sale_out_qty' => $saleTotalsRaw->net_sale_out_qty ?? '0'],
        );
        $kpis = $this->projector->wasteKpis($kpiRaw, $withValues);

        $paginator = $this->selectWasteColumns(clone $wasteBase)
            ->orderByDesc('w.created_at')
            ->orderByDesc('w.id')
            ->paginate($perPage, ['*'], 'page', $page);

        $drivers = $this->wasteDrivers($wasteBase, $withValues);
        $reasons = $this->wasteReasons($wasteBase, $withValues);
        $trend = $this->wasteTrend($range, $wasteBase, $saleBase, $withValues);

        return [
            'period' => $range->toArray(),
            'kpis' => $kpis,
            'summary' => $kpis,
            'top_waste_drivers' => $drivers,
            'top_drivers' => $drivers,
            'by_reason' => $reasons,
            'reason_breakdown' => $reasons,
            'trend' => $trend,
            'data' => collect($paginator->items())
                ->map(fn (object $row): array => $this->projector->wasteRow($row, $withValues, $range->timezone))
                ->all(),
            'meta' => $this->meta($paginator),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function wasteBaseQuery(ReportDateRange $range, int $outletId, array $filters): Builder
    {
        $query = DB::table('stock_movements as w')
            ->join('raw_materials as rm', 'rm.id', '=', 'w.raw_material_id')
            ->leftJoin('raw_material_categories as cat', 'cat.id', '=', 'rm.category_id')
            ->leftJoin('users as u', 'u.id', '=', 'w.user_id')
            ->leftJoin('stock_movements as rev', function (JoinClause $join) use ($range): void {
                $join->on('rev.reference_movement_id', '=', 'w.id')
                    ->on('rev.outlet_id', '=', 'w.outlet_id')
                    ->whereIn('rev.movement_type', ['REVERSAL', 'SALE_REVERSAL'])
                    ->where('rev.created_at', '>=', $range->startUtc)
                    ->where('rev.created_at', '<', $range->endUtc);
            })
            ->where('w.outlet_id', $outletId)
            ->where('w.movement_type', 'WASTE_OUT')
            ->where('w.created_at', '>=', $range->startUtc)
            ->where('w.created_at', '<', $range->endUtc);

        return $this->applyMaterialFilters($query, 'rm', 'cat', $filters);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function wasteSaleBaseQuery(ReportDateRange $range, int $outletId, array $filters): Builder
    {
        $query = DB::table('stock_movements as s')
            ->join('raw_materials as rm', 'rm.id', '=', 's.raw_material_id')
            ->leftJoin('raw_material_categories as cat', 'cat.id', '=', 'rm.category_id')
            ->leftJoin('stock_movements as srev', function (JoinClause $join) use ($range): void {
                $join->on('srev.reference_movement_id', '=', 's.id')
                    ->on('srev.outlet_id', '=', 's.outlet_id')
                    ->whereIn('srev.movement_type', ['REVERSAL', 'SALE_REVERSAL'])
                    ->where('srev.created_at', '>=', $range->startUtc)
                    ->where('srev.created_at', '<', $range->endUtc);
            })
            ->where('s.outlet_id', $outletId)
            ->where('s.movement_type', 'SALE_OUT')
            ->where('s.created_at', '>=', $range->startUtc)
            ->where('s.created_at', '<', $range->endUtc);

        return $this->applyMaterialFilters($query, 'rm', 'cat', $filters);
    }

    private function selectWasteColumns(Builder $query): Builder
    {
        return $query
            ->select([
                'w.id',
                'w.raw_material_id',
                'rm.sku',
                'rm.name as material_name',
                'rm.category_id',
                'cat.name as category_name',
                'w.movement_type',
                'w.reason',
                'w.reference_id',
                'w.created_at',
                'w.unit_cost_snapshot',
                'w.value_before',
                'w.value_delta',
                'w.value_after',
                'w.cost_source',
                'w.cost_input_mode',
                'u.id as user_id',
                'u.name as user_name',
                'u.role as user_role',
                'rev.id as reversed_by_movement_id',
            ])
            ->selectRaw(
                'ABS(w.qty_delta) AS waste_qty,
                 COALESCE(ABS(rev.qty_delta), 0) AS reversed_qty,
                 GREATEST(ABS(w.qty_delta) - COALESCE(ABS(rev.qty_delta), 0), 0) AS net_waste_qty,
                 CASE WHEN rev.id IS NULL THEN 0 ELSE 1 END AS is_reversed'
            );
    }

    private function wasteAggregateSelect(string $wasteAlias, string $reversalAlias): string
    {
        $wUnvalued = $this->unvaluedSql($wasteAlias);
        $revUnvalued = $this->unvaluedSql($reversalAlias);

        return "COUNT(*) AS waste_count,
                COUNT({$reversalAlias}.id) AS reversed_count,
                COALESCE(SUM(ABS({$wasteAlias}.qty_delta)), 0) AS gross_waste_qty,
                COALESCE(SUM(ABS(COALESCE({$reversalAlias}.qty_delta, 0))), 0) AS reversed_waste_qty,
                COALESCE(SUM(GREATEST(ABS({$wasteAlias}.qty_delta) - ABS(COALESCE({$reversalAlias}.qty_delta, 0)), 0)), 0) AS net_waste_qty,
                COUNT(*) FILTER (WHERE {$wUnvalued}) AS unvalued_waste_count,
                COUNT(*) FILTER (WHERE NOT ({$wUnvalued})) AS valued_waste_count,
                COUNT({$reversalAlias}.id) FILTER (WHERE {$reversalAlias}.id IS NOT NULL AND ({$revUnvalued})) AS unvalued_reversal_count,
                COUNT({$reversalAlias}.id) FILTER (WHERE {$reversalAlias}.id IS NOT NULL AND NOT ({$revUnvalued})) AS valued_reversal_count,
                COALESCE(SUM(ABS({$wasteAlias}.value_delta)) FILTER (WHERE NOT ({$wUnvalued})), 0) AS gross_waste_value,
                COALESCE(SUM(ABS({$reversalAlias}.value_delta)) FILTER (WHERE {$reversalAlias}.id IS NOT NULL AND NOT ({$revUnvalued})), 0) AS reversed_waste_value";
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function wasteDrivers(Builder $base, bool $withValues): array
    {
        return (clone $base)
            ->groupBy('w.raw_material_id', 'rm.sku', 'rm.name', 'rm.category_id', 'cat.name')
            ->selectRaw(
                'w.raw_material_id, rm.sku, rm.name AS material_name, rm.category_id, cat.name AS category_name, '
                .$this->wasteAggregateSelect('w', 'rev')
            )
            ->orderByRaw('SUM(GREATEST(ABS(w.qty_delta) - ABS(COALESCE(rev.qty_delta, 0)), 0)) DESC')
            ->orderBy('w.raw_material_id')
            ->limit(10)
            ->get()
            ->map(fn (object $row): array => $this->projector->wasteDriverRow($row, $withValues))
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function wasteReasons(Builder $base, bool $withValues): array
    {
        return (clone $base)
            ->groupBy('w.reason')
            ->selectRaw('w.reason, '.$this->wasteAggregateSelect('w', 'rev'))
            ->orderByRaw('SUM(GREATEST(ABS(w.qty_delta) - ABS(COALESCE(rev.qty_delta, 0)), 0)) DESC')
            ->orderBy('w.reason')
            ->limit(20)
            ->get()
            ->map(fn (object $row): array => $this->projector->wasteReasonRow($row, $withValues))
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function wasteTrend(
        ReportDateRange $range,
        Builder $wasteBase,
        Builder $saleBase,
        bool $withValues,
    ): array {
        $timezone = $range->timezone;

        $wasteDays = (clone $wasteBase)
            ->selectRaw("((w.created_at AT TIME ZONE 'UTC') AT TIME ZONE ?)::date AS local_date", [$timezone])
            ->selectRaw($this->wasteAggregateSelect('w', 'rev'))
            ->groupByRaw('1')
            ->get()
            ->keyBy(fn (object $row): string => (string) $row->local_date);

        $saleDays = (clone $saleBase)
            ->selectRaw("((s.created_at AT TIME ZONE 'UTC') AT TIME ZONE ?)::date AS local_date", [$timezone])
            ->selectRaw('COALESCE(SUM(GREATEST(ABS(s.qty_delta) - ABS(COALESCE(srev.qty_delta, 0)), 0)), 0) AS net_sale_out_qty')
            ->groupByRaw('1')
            ->get()
            ->keyBy(fn (object $row): string => (string) $row->local_date);

        $trend = [];
        $cursor = CarbonImmutable::parse($range->dateFrom, $timezone)->startOfDay();
        $last = CarbonImmutable::parse($range->dateTo, $timezone)->startOfDay();

        while ($cursor->lessThanOrEqualTo($last)) {
            $date = $cursor->format('Y-m-d');
            $wasteRow = $wasteDays->get($date);
            $saleRow = $saleDays->get($date);

            $raw = (object) [
                'local_date' => $date,
                'waste_count' => (int) ($wasteRow->waste_count ?? 0),
                'reversed_count' => (int) ($wasteRow->reversed_count ?? 0),
                'gross_waste_qty' => $wasteRow->gross_waste_qty ?? '0',
                'reversed_waste_qty' => $wasteRow->reversed_waste_qty ?? '0',
                'net_waste_qty' => $wasteRow->net_waste_qty ?? '0',
                'net_sale_out_qty' => $saleRow->net_sale_out_qty ?? '0',
                'unvalued_waste_count' => (int) ($wasteRow->unvalued_waste_count ?? 0),
                'valued_waste_count' => (int) ($wasteRow->valued_waste_count ?? 0),
                'unvalued_reversal_count' => (int) ($wasteRow->unvalued_reversal_count ?? 0),
                'valued_reversal_count' => (int) ($wasteRow->valued_reversal_count ?? 0),
                'gross_waste_value' => $wasteRow->gross_waste_value ?? '0',
                'reversed_waste_value' => $wasteRow->reversed_waste_value ?? '0',
            ];

            $trend[] = $this->projector->wasteTrendRow($raw, $withValues);
            $cursor = $cursor->addDay();
        }

        return $trend;
    }

    // ==========================================
    // STOCK CARD
    // ==========================================

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function stockCard(ReportDateRange $range, Outlet $outlet, array $filters, bool $withValues): array
    {
        $outletId = (int) $outlet->id;
        $materialId = (int) $filters['raw_material_id'];
        $material = $this->stockCardMaterial($materialId);

        if ($material === null) {
            throw (new ModelNotFoundException)->setModel(RawMaterial::class, [$materialId]);
        }

        $openingQty = (string) DB::table('stock_movements')
            ->where('outlet_id', $outletId)
            ->where('raw_material_id', $materialId)
            ->where('created_at', '<', $range->startUtc)
            ->sum('qty_delta');

        $periodNet = (string) DB::table('stock_movements')
            ->where('outlet_id', $outletId)
            ->where('raw_material_id', $materialId)
            ->where('created_at', '>=', $range->startUtc)
            ->where('created_at', '<', $range->endUtc)
            ->sum('qty_delta');

        $openingQty = InventoryReportProjector::qty($openingQty);
        $closingQty = InventoryReportProjector::qty(bcadd($openingQty, $periodNet, BcMath::SCALE));

        $base = $this->stockCardBaseQuery($range, $outletId, $materialId, $filters);
        $perPage = $this->perPage($filters, 20);
        $page = $this->page($filters);

        $paginator = $this->selectStockCardColumns(clone $base)
            ->orderBy('sm.created_at')
            ->orderBy('sm.id')
            ->paginate($perPage, ['*'], 'page', $page);

        $materialData = [
            'raw_material_id' => (int) $material->raw_material_id,
            'sku' => $material->sku,
            'name' => $material->name,
            'category_id' => $material->category_id !== null ? (int) $material->category_id : null,
            'category_name' => $material->category_name,
            'base_unit_code' => $material->base_unit_code,
        ];

        $result = [
            'period' => $range->toArray(),
            'material' => $materialData,
            'period_opening_qty' => $openingQty,
            'period_closing_qty' => $closingQty,
            'opening_qty' => $openingQty,
            'closing_qty' => $closingQty,
            'data' => collect($paginator->items())
                ->map(fn (object $row): array => $this->projector->stockCardRow($row, $withValues, $range->timezone))
                ->all(),
            'meta' => $this->meta($paginator),
        ];

        if ($withValues) {
            $result = array_merge(
                $result,
                $this->stockCardHeaderValues($range, $outletId, $materialId),
            );
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function stockCardBaseQuery(ReportDateRange $range, int $outletId, int $materialId, array $filters): Builder
    {
        $query = DB::table('stock_movements as sm')
            ->join('raw_materials as rm', 'rm.id', '=', 'sm.raw_material_id')
            ->leftJoin('raw_material_categories as cat', 'cat.id', '=', 'rm.category_id')
            ->leftJoin('users as u', 'u.id', '=', 'sm.user_id')
            ->leftJoin('stock_movements as rev', function (JoinClause $join): void {
                $join->on('rev.reference_movement_id', '=', 'sm.id')
                    ->on('rev.outlet_id', '=', 'sm.outlet_id')
                    ->whereIn('rev.movement_type', ['REVERSAL', 'SALE_REVERSAL']);
            })
            ->where('sm.outlet_id', $outletId)
            ->where('sm.raw_material_id', $materialId)
            ->where('sm.created_at', '>=', $range->startUtc)
            ->where('sm.created_at', '<', $range->endUtc);

        if (! empty($filters['movement_type'])) {
            $query->where('sm.movement_type', (string) $filters['movement_type']);
        }

        return $query;
    }

    private function selectStockCardColumns(Builder $query): Builder
    {
        return $query->select([
            'sm.id',
            'sm.created_at',
            'sm.movement_type',
            'sm.raw_material_id',
            'rm.sku',
            'rm.name as material_name',
            'rm.category_id',
            'cat.name as category_name',
            'sm.qty_delta',
            'sm.balance_before',
            'sm.balance_after',
            'sm.reason',
            'sm.reference_id',
            'sm.reference_movement_id',
            'sm.unit_cost_snapshot',
            'sm.gross_total_cost',
            'sm.discount_amount',
            'sm.allocated_extra_cost',
            'sm.net_total_cost',
            'sm.wac_before',
            'sm.wac_after',
            'sm.value_before',
            'sm.value_delta',
            'sm.value_after',
            'sm.cost_source',
            'sm.cost_input_mode',
            'u.id as user_id',
            'u.name as user_name',
            'u.role as user_role',
            'rev.id as reversed_by_movement_id',
        ]);
    }

    private function stockCardMaterial(int $materialId): ?object
    {
        return DB::table('raw_materials as rm')
            ->leftJoin('raw_material_categories as cat', 'cat.id', '=', 'rm.category_id')
            ->leftJoin('units as bu', 'bu.id', '=', 'rm.base_unit_id')
            ->where('rm.id', $materialId)
            ->selectRaw(
                'rm.id AS raw_material_id, rm.sku, rm.name, rm.category_id, cat.name AS category_name, COALESCE(bu.code, rm.unit) AS base_unit_code'
            )
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function stockCardHeaderValues(ReportDateRange $range, int $outletId, int $materialId): array
    {
        $unvalued = $this->unvaluedSql('sm');

        $openingLatest = DB::table('stock_movements as sm')
            ->where('sm.outlet_id', $outletId)
            ->where('sm.raw_material_id', $materialId)
            ->where('sm.created_at', '<', $range->startUtc)
            ->selectRaw("sm.value_after, CASE WHEN {$unvalued} THEN 1 ELSE 0 END AS is_unvalued")
            ->orderByDesc('sm.created_at')
            ->orderByDesc('sm.id')
            ->first();

        $closingLatest = DB::table('stock_movements as sm')
            ->where('sm.outlet_id', $outletId)
            ->where('sm.raw_material_id', $materialId)
            ->where('sm.created_at', '<', $range->endUtc)
            ->selectRaw("sm.value_after, CASE WHEN {$unvalued} THEN 1 ELSE 0 END AS is_unvalued")
            ->orderByDesc('sm.created_at')
            ->orderByDesc('sm.id')
            ->first();

        $period = DB::table('stock_movements as sm')
            ->where('sm.outlet_id', $outletId)
            ->where('sm.raw_material_id', $materialId)
            ->where('sm.created_at', '>=', $range->startUtc)
            ->where('sm.created_at', '<', $range->endUtc)
            ->selectRaw(
                "COUNT(*) AS movement_count,
                 COUNT(*) FILTER (WHERE {$unvalued}) AS unvalued_movements_count,
                 COUNT(*) FILTER (WHERE NOT ({$unvalued})) AS valued_movements_count,
                 COALESCE(SUM(sm.value_delta) FILTER (WHERE NOT ({$unvalued})), 0) AS valued_value_delta"
            )
            ->first();

        $openingUnvalued = $openingLatest !== null
            && ((int) $openingLatest->is_unvalued === 1 || $openingLatest->value_after === null);
        $closingUnvalued = $closingLatest !== null
            && ((int) $closingLatest->is_unvalued === 1 || $closingLatest->value_after === null);

        $openingValue = $openingLatest === null
            ? '0.00'
            : ($openingUnvalued ? null : ReportMath::money((string) $openingLatest->value_after));
        $closingValue = $closingLatest === null
            ? '0.00'
            : ($closingUnvalued ? null : ReportMath::money((string) $closingLatest->value_after));

        $movementCount = (int) ($period->movement_count ?? 0);
        $valuedCount = (int) ($period->valued_movements_count ?? 0);
        $unvaluedCount = (int) ($period->unvalued_movements_count ?? 0);
        $valueDelta = $movementCount === 0
            ? '0.00'
            : ($valuedCount === 0 ? null : ReportMath::money((string) ($period->valued_value_delta ?? '0')));

        return [
            'period_opening_value' => $openingValue,
            'period_closing_value' => $closingValue,
            'opening_value' => $openingValue,
            'closing_value' => $closingValue,
            'value_delta' => $valueDelta,
            'unvalued_movements_count' => $unvaluedCount,
            'has_legacy_unvalued' => $unvaluedCount > 0 || $openingUnvalued || $closingUnvalued,
        ];
    }

    // ==========================================
    // CSV EXPORT
    // ==========================================

    /**
     * @param  array<string, mixed>  $filters
     * @return array{count: int, headers: list<string>, rows: \Generator<int, array<string, string>>, text_columns: list<string>}
     */
    public function exportData(
        string $type,
        ReportDateRange $range,
        Outlet $outlet,
        array $filters,
        bool $withValues,
    ): array {
        return match ($type) {
            'summary' => $this->exportSummary($range, $outlet, $filters, $withValues),
            'adjustments' => $this->exportAdjustments($range, $outlet, $filters, $withValues),
            'waste' => $this->exportWaste($range, $outlet, $filters, $withValues),
            'stock-card' => $this->exportStockCard($range, $outlet, $filters, $withValues),
            default => throw new \InvalidArgumentException("Unsupported inventory export type [{$type}]."),
        };
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{count: int, headers: list<string>, rows: \Generator<int, array<string, string>>, text_columns: list<string>}
     */
    private function exportSummary(ReportDateRange $range, Outlet $outlet, array $filters, bool $withValues): array
    {
        $outletId = (int) $outlet->id;
        $base = $this->summaryBaseQuery($range, $outletId, $filters);
        $headers = [
            'raw_material_id', 'sku', 'name', 'category_id', 'category_name', 'base_unit_code',
            'opening_qty', 'inbound_qty', 'sale_out_qty', 'waste_out_qty', 'manual_out_qty',
            'adjustment_qty', 'reversal_qty', 'net_change_qty', 'closing_qty', 'movement_count',
        ];

        if ($withValues) {
            $headers = [
                ...$headers,
                'opening_value', 'value_delta', 'closing_value', 'unvalued_movements_count', 'has_legacy_unvalued',
            ];
        }

        $query = $base->orderBy('rm.name')->orderBy('rm.id');
        $count = DB::query()->fromSub(clone $query, 's')->count();
        $projector = $this->projector;
        $rows = (function () use ($query, $projector, $withValues, $headers): \Generator {
            foreach ($query->cursor() as $row) {
                yield $this->normalizeCsvRow($projector->summaryRow($row, $withValues), $headers);
            }
        })();

        return [
            'count' => $count,
            'headers' => $headers,
            'rows' => $rows,
            'text_columns' => ['sku', 'name', 'category_name', 'base_unit_code'],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{count: int, headers: list<string>, rows: \Generator<int, array<string, string>>, text_columns: list<string>}
     */
    private function exportAdjustments(ReportDateRange $range, Outlet $outlet, array $filters, bool $withValues): array
    {
        $outletId = (int) $outlet->id;
        $base = $this->adjustmentBaseQuery($range, $outletId, $filters);
        $headers = [
            'id', 'raw_material_id', 'sku', 'material_name', 'category_id', 'category_name',
            'movement_type', 'qty_system', 'qty_actual', 'variance_qty', 'direction',
            'reason', 'reference_id', 'is_reversed', 'reversed_by_movement_id',
            'user_name', 'approver_name', 'created_at',
        ];

        if ($withValues) {
            $headers = [
                ...$headers,
                'unit_cost_snapshot', 'value_before', 'value_delta', 'value_after',
                'gross_total_cost', 'discount_amount', 'allocated_extra_cost', 'net_total_cost',
                'wac_before', 'wac_after', 'cost_source', 'cost_input_mode', 'is_unvalued',
            ];
        }

        $count = (clone $base)->count('sm.id');
        $query = $this->selectAdjustmentColumns($base)
            ->orderByDesc('sm.created_at')
            ->orderByDesc('sm.id');
        $projector = $this->projector;
        $timezone = $range->timezone;
        $rows = (function () use ($query, $projector, $withValues, $timezone, $headers): \Generator {
            foreach ($query->cursor() as $row) {
                yield $this->normalizeCsvRow($projector->adjustmentRow($row, $withValues, $timezone), $headers);
            }
        })();

        return [
            'count' => $count,
            'headers' => $headers,
            'rows' => $rows,
            'text_columns' => ['sku', 'material_name', 'category_name', 'movement_type', 'direction', 'reason', 'reference_id', 'user_name', 'approver_name', 'created_at', 'cost_source', 'cost_input_mode'],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{count: int, headers: list<string>, rows: \Generator<int, array<string, string>>, text_columns: list<string>}
     */
    private function exportWaste(ReportDateRange $range, Outlet $outlet, array $filters, bool $withValues): array
    {
        $outletId = (int) $outlet->id;
        $base = $this->wasteBaseQuery($range, $outletId, $filters);
        $headers = [
            'id', 'raw_material_id', 'sku', 'material_name', 'category_id', 'category_name',
            'movement_type', 'waste_qty', 'reversed_qty', 'net_waste_qty', 'is_reversed',
            'reversed_by_movement_id', 'reason', 'reference_id', 'user_name', 'created_at',
        ];

        if ($withValues) {
            $headers = [
                ...$headers,
                'unit_cost_snapshot', 'value_before', 'value_delta', 'value_after',
                'cost_source', 'cost_input_mode', 'is_unvalued',
            ];
        }

        $count = (clone $base)->count('w.id');
        $query = $this->selectWasteColumns($base)
            ->orderByDesc('w.created_at')
            ->orderByDesc('w.id');
        $projector = $this->projector;
        $timezone = $range->timezone;
        $rows = (function () use ($query, $projector, $withValues, $timezone, $headers): \Generator {
            foreach ($query->cursor() as $row) {
                yield $this->normalizeCsvRow($projector->wasteRow($row, $withValues, $timezone), $headers);
            }
        })();

        return [
            'count' => $count,
            'headers' => $headers,
            'rows' => $rows,
            'text_columns' => ['sku', 'material_name', 'category_name', 'movement_type', 'reason', 'reference_id', 'user_name', 'created_at', 'cost_source', 'cost_input_mode'],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{count: int, headers: list<string>, rows: \Generator<int, array<string, string>>, text_columns: list<string>}
     */
    private function exportStockCard(ReportDateRange $range, Outlet $outlet, array $filters, bool $withValues): array
    {
        $outletId = (int) $outlet->id;
        $materialId = (int) ($filters['raw_material_id'] ?? 0);
        $material = $this->stockCardMaterial($materialId);

        if ($material === null) {
            throw (new ModelNotFoundException)->setModel(RawMaterial::class, [$materialId]);
        }

        $headers = [
            'id', 'created_at', 'movement_type', 'raw_material_id', 'sku', 'material_name',
            'category_id', 'category_name', 'qty_delta', 'balance_before', 'balance_after',
            'reason', 'reference_id', 'reference_movement_id', 'is_reversal',
            'reversed_by_movement_id', 'user_name',
        ];

        if ($withValues) {
            $headers = [
                ...$headers,
                'unit_cost_snapshot', 'gross_total_cost', 'discount_amount', 'allocated_extra_cost',
                'net_total_cost', 'wac_before', 'wac_after', 'value_before', 'value_delta',
                'value_after', 'cost_source', 'cost_input_mode', 'is_unvalued',
            ];
        }

        $base = $this->stockCardBaseQuery($range, $outletId, $materialId, $filters);
        $count = (clone $base)->count('sm.id');
        $query = $this->selectStockCardColumns($base)
            ->orderBy('sm.created_at')
            ->orderBy('sm.id');
        $projector = $this->projector;
        $timezone = $range->timezone;
        $rows = (function () use ($query, $projector, $withValues, $timezone, $headers): \Generator {
            foreach ($query->cursor() as $row) {
                yield $this->normalizeCsvRow($projector->stockCardRow($row, $withValues, $timezone), $headers);
            }
        })();

        return [
            'count' => $count,
            'headers' => $headers,
            'rows' => $rows,
            'text_columns' => ['movement_type', 'sku', 'material_name', 'category_name', 'reason', 'reference_id', 'created_at', 'user_name', 'cost_source', 'cost_input_mode'],
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $headers
     * @return array<string, string>
     */
    private function normalizeCsvRow(array $row, array $headers): array
    {
        $normalized = [];

        foreach ($headers as $header) {
            $value = $row[$header] ?? null;

            if (is_bool($value)) {
                $value = $value ? 'true' : 'false';
            }

            $normalized[$header] = $value === null ? '' : (string) $value;
        }

        return $normalized;
    }

    // ==========================================
    // SHARED HELPERS
    // ==========================================

    private function unvaluedSql(string $alias): string
    {
        return "({$alias}.cost_source = 'legacy_unvalued' OR {$alias}.cost_source IS NULL OR {$alias}.value_delta IS NULL OR {$alias}.unit_cost_snapshot IS NULL)";
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyMaterialFilters(Builder $query, string $materialAlias, string $categoryAlias, array $filters): Builder
    {
        if (! empty($filters['category_id'])) {
            $query->where("{$materialAlias}.category_id", (int) $filters['category_id']);
        }

        $search = trim((string) ($filters['search'] ?? ''));

        if ($search !== '') {
            $needle = '%'.$search.'%';
            $query->where(function (Builder $inner) use ($materialAlias, $categoryAlias, $needle): void {
                $inner->where("{$materialAlias}.name", 'ilike', $needle)
                    ->orWhere("{$materialAlias}.sku", 'ilike', $needle)
                    ->orWhere("{$categoryAlias}.name", 'ilike', $needle);
            });
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function perPage(array $filters, int $default): int
    {
        return min(max((int) ($filters['per_page'] ?? $default), 1), 100);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function page(array $filters): int
    {
        return max((int) ($filters['page'] ?? 1), 1);
    }

    /**
     * @return array{current_page: int, last_page: int, per_page: int, total: int}
     */
    private function meta(LengthAwarePaginator $paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ];
    }
}
