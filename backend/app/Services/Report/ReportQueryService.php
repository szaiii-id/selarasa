<?php

declare(strict_types=1);

namespace App\Services\Report;

use App\DTOs\Report\ReportDateRange;
use App\Models\CashierShift;
use App\Models\OpenBill;
use App\Models\OpenBillItem;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\PaymentIntent;
use App\Models\PaymentRefund;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Support\BcMath;
use App\Support\ReportMath;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Read-only report queries (PRD-SR-REP-001).
 *
 * All filtering happens on the half-open UTC interval so PostgreSQL can use
 * the B-Tree indexes; groupings and revenue math run afterwards. Money stays a
 * bcmath string from SQL NUMERIC through to the resource.
 */
final class ReportQueryService
{
    /** Costed order cohort: known HPP (0 for not_applicable). */
    private const COSTED = "hpp_status IN ('complete','not_applicable') AND total_hpp_snapshot IS NOT NULL";

    /**
     * @param  array<string, mixed>  $filters
     */
    public function dashboard(ReportDateRange $range, Outlet $outlet, array $filters = []): array
    {
        $outletId = (int) $outlet->id;

        $current = $this->aggregate($range->startUtc, $range->endUtc, $outletId, $filters);
        $previous = $this->aggregate($range->previousStartUtc, $range->previousEndUtc, $outletId, $filters);
        $void = $this->voidCohort($range, $outletId, $filters);

        $kpi = [
            ...$this->kpi($current),
            'voided_cohort_count' => $void['voided_cohort_count'],
            'void_rate_percent' => $this->voidRate($current, $void),
            'target_food_cost_percent' => $this->targetFoodCost($outletId),
        ];

        $todayStart = CarbonImmutable::now($range->timezone)->startOfDay();
        $todayEnd = $todayStart->addDay();
        $postCloseToday = $this->postCloseVoidBetween($outletId, $todayStart->utc(), $todayEnd->utc());

        return [
            'period' => $range->toArray(),
            'kpi' => $kpi,
            'previous_kpi' => $this->kpi($previous),
            'delta_percent' => [
                'grand_total' => ReportMath::delta($kpi['grand_total'], $this->kpi($previous)['grand_total']),
                'net_proceeds' => ReportMath::delta($kpi['net_proceeds'], $this->kpi($previous)['net_proceeds']),
                'completed_order_count' => ReportMath::delta((string) $kpi['completed_order_count'], (string) $this->kpi($previous)['completed_order_count']),
                'aov' => ReportMath::delta((string) ($kpi['aov'] ?? '0'), (string) ($this->kpi($previous)['aov'] ?? '0')),
                'gross_margin_percent' => ReportMath::delta((string) ($kpi['gross_margin_percent'] ?? '0'), (string) ($this->kpi($previous)['gross_margin_percent'] ?? '0')),
            ],
            'trend' => $this->trend($range, $outletId, $filters),
            'by_channel' => $this->channelBreakdown($range->startUtc, $range->endUtc, $outletId, $filters),
            'top_variants' => $this->topVariants($range->startUtc, $range->endUtc, $outletId, $filters),
            'cash_summary' => $this->cashSummary($range, $outletId),
            'alerts' => $this->alerts($range, $outletId, $postCloseToday),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function sales(ReportDateRange $range, Outlet $outlet, array $filters = []): array
    {
        $outletId = (int) $outlet->id;

        $current = $this->aggregate($range->startUtc, $range->endUtc, $outletId, $filters);
        $previous = $this->aggregate($range->previousStartUtc, $range->previousEndUtc, $outletId, $filters);
        $void = $this->voidCohort($range, $outletId, $filters);
        $kpi = [
            ...$this->kpi($current),
            'voided_cohort_count' => $void['voided_cohort_count'],
            'voided_cohort_total' => $void['voided_cohort_total'],
            'void_rate_percent' => $this->voidRate($current, $void),
        ];
        $previousKpi = $this->kpi($previous);

        return [
            'period' => $range->toArray(),
            'summary' => $kpi,
            'previous_summary' => $previousKpi,
            'delta_percent' => [
                'grand_total' => ReportMath::delta($kpi['grand_total'], $previousKpi['grand_total']),
                'net_proceeds' => ReportMath::delta($kpi['net_proceeds'], $previousKpi['net_proceeds']),
                'completed_order_count' => ReportMath::delta((string) $kpi['completed_order_count'], (string) $previousKpi['completed_order_count']),
                'aov' => ReportMath::delta((string) ($kpi['aov'] ?? '0'), (string) ($previousKpi['aov'] ?? '0')),
            ],
            'trend' => $this->trend($range, $outletId, $filters),
            'by_channel' => $this->channelBreakdown($range->startUtc, $range->endUtc, $outletId, $filters),
            'by_payment_method' => $this->paymentMethodBreakdown($range->startUtc, $range->endUtc, $outletId, $filters),
            'payment_views' => $this->paymentViews($range->startUtc, $range->endUtc, $outletId, $filters),
            'void_cohort' => $void,
            'post_close_void_activity' => $this->postCloseVoidActivity($range, $outletId),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function products(ReportDateRange $range, Outlet $outlet, array $filters = []): LengthAwarePaginator
    {
        $outletId = (int) $outlet->id;
        $perPage = min(max((int) ($filters['per_page'] ?? 20), 1), 100);
        $groupBy = ($filters['group_by'] ?? 'variant') === 'product' ? 'oi.product_id' : 'oi.product_variant_id';
        $sort = (string) ($filters['sort_by'] ?? 'quantity');
        $categoryIds = $this->categoryIds(isset($filters['category_id']) ? (int) $filters['category_id'] : null);

        $query = $this->saleLineSource($outletId, $range->startUtc, $range->endUtc)
            // No deleted_at filter: historical order items must survive a
            // product/category soft delete.
            ->leftJoin('products as pr', 'pr.id', '=', 'oi.product_id')
            ->when(
                isset($filters['channel_id']) && $filters['channel_id'],
                fn (Builder $query, mixed $channelId) => $query->where('oi.sales_channel_id', (int) $channelId),
            )
            ->when(
                $categoryIds !== [],
                fn (Builder $query) => $query->whereIn('pr.category_id', $categoryIds),
            )
            ->when(
                isset($filters['search']) && trim((string) $filters['search']) !== '',
                fn (Builder $query) => $query->where(fn (Builder $inner) => $inner
                    ->where('oi.product_name_snapshot', 'ilike', '%'.trim((string) $filters['search']).'%')
                    ->orWhere('oi.variant_name_snapshot', 'ilike', '%'.trim((string) $filters['search']).'%')
                    ->orWhere('oi.sku_snapshot', 'ilike', '%'.trim((string) $filters['search']).'%')),
            );

        $query->groupBy($groupBy)
            ->selectRaw(
                "{$groupBy} as group_id,
                 MAX(oi.product_name_snapshot) as product_name,
                 MAX(oi.variant_name_snapshot) as variant_name,
                 MAX(oi.sku_snapshot) as sku,
                 SUM(oi.quantity) as quantity,
                 COALESCE(SUM(oi.line_subtotal), 0) as subtotal,
                 COUNT(*) as line_count,
                 COALESCE(SUM(CASE WHEN oi.hpp_status IN ('complete','not_applicable') THEN 1 ELSE 0 END), 0) as costed_line_count,
                 COALESCE(SUM(CASE WHEN oi.hpp_status IN ('complete','not_applicable') THEN COALESCE(oi.line_hpp_snapshot, 0) ELSE 0 END), 0) as costed_total_hpp,
                 COALESCE(SUM(CASE WHEN oi.hpp_status IN ('complete','not_applicable')
                     THEN ROUND(oi.line_subtotal * (1 - oi.commission_percent_snapshot / 100), 2) ELSE 0 END), 0) as costed_net_proceeds"
            );

        match ($sort) {
            'subtotal' => $query->orderByDesc('subtotal'),
            'gross_margin' => $query->orderByRaw('(costed_net_proceeds - costed_total_hpp) DESC'),
            default => $query->orderByDesc('quantity'),
        };

        $query->orderBy($groupBy);

        $paginator = $query->paginate($perPage);
        $paginator->setCollection(
            $paginator->getCollection()->map(
                fn (mixed $row): array => $this->mapProductRow((object) $row, $groupBy)
            )
        );

        return $paginator;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function shifts(ReportDateRange $range, Outlet $outlet, array $filters = []): array
    {
        $outletId = (int) $outlet->id;
        $perPage = min(max((int) ($filters['per_page'] ?? 15), 1), 50);

        $base = DB::table('cashier_shift_reconciliations as r')
            ->join('cashier_shifts as cs', 'cs.id', '=', 'r.cashier_shift_id')
            ->join('users as u', 'u.id', '=', 'cs.user_id')
            ->where('r.outlet_id', $outletId)
            ->where('r.shift_ended_at', '>=', $range->startUtc)
            ->where('r.shift_ended_at', '<', $range->endUtc);

        $aggregate = (clone $base)->selectRaw(
            'COUNT(*) as reconciled_count,
             COALESCE(SUM(r.cash_sales_gross), 0) as cash_sales_gross,
             COALESCE(SUM(r.aggregator_sales_total), 0) as aggregator_sales_total,
             COALESCE(SUM(r.cash_in_total), 0) as cash_in_total,
             COALESCE(SUM(r.cash_out_total), 0) as cash_out_total,
             COALESCE(SUM(r.expected_balance), 0) as expected_balance,
             COALESCE(SUM(r.closing_balance), 0) as closing_balance,
             COALESCE(SUM(r.variance), 0) as total_variance,
             COALESCE(SUM(CASE WHEN r.variance < 0 THEN 1 ELSE 0 END), 0) as short_count,
             COALESCE(SUM(CASE WHEN r.variance > 0 THEN 1 ELSE 0 END), 0) as over_count,
             COALESCE(SUM(CASE WHEN r.variance = 0 THEN 1 ELSE 0 END), 0) as balanced_count'
        )->first();

        $list = (clone $base)
            ->select([
                'r.id as reconciliation_id',
                'r.cashier_shift_id as shift_id',
                'r.reconciliation_type',
                'r.shift_ended_at',
                'r.reconciled_at',
                'r.expected_balance',
                'r.closing_balance',
                'r.variance',
                'r.requires_variance_note',
                'r.cash_sales_gross',
                'r.aggregator_sales_total',
                'r.cash_in_total',
                'r.cash_out_total',
                'u.name as cashier_name',
                'cs.opening_balance',
                'cs.reconciliation_status',
            ])
            ->orderByDesc('r.shift_ended_at')
            ->orderByDesc('r.id')
            ->paginate($perPage);

        $shiftIds = collect($list->items())->pluck('shift_id')->all();
        $postClose = $this->postCloseTotalsForShifts($shiftIds);
        $cashSummary = $this->cashSummary($range, $outletId);

        $list->setCollection(
            $list->getCollection()->map(
                fn (mixed $row): array => $this->mapShiftRow((object) $row, $postClose)
            )
        );

        $postCloseTotal = '0';

        foreach ($postClose as $entry) {
            $postCloseTotal = bcadd($postCloseTotal, (string) $entry['total'], BcMath::SCALE);
        }

        $remoteOrders = DB::table('orders')
            ->where('outlet_id', $outletId)
            ->where('is_remote_order', true)
            ->where('status', Order::STATUS_COMPLETED)
            ->where('completed_at', '>=', $range->startUtc)
            ->where('completed_at', '<', $range->endUtc)
            ->selectRaw('COUNT(*) as order_count, COALESCE(SUM(grand_total), 0) as grand_total, COALESCE(SUM(net_proceeds), 0) as net_proceeds')
            ->first();
        $remoteGroup = [
            'order_count' => ReportMath::count($remoteOrders->order_count ?? 0),
            'grand_total' => ReportMath::money($remoteOrders->grand_total ?? '0'),
            'net_proceeds' => ReportMath::money($remoteOrders->net_proceeds ?? '0'),
        ];

        return [
            'period' => $range->toArray(),
            'summary' => [
                'reconciled_count' => ReportMath::count($aggregate->reconciled_count),
                'remote_order_count' => $remoteGroup['order_count'],
                'remote_grand_total' => $remoteGroup['grand_total'],
                'balanced_count' => ReportMath::count($aggregate->balanced_count),
                'short_count' => ReportMath::count($aggregate->short_count),
                'over_count' => ReportMath::count($aggregate->over_count),
                'cash_sales_gross' => ReportMath::money($aggregate->cash_sales_gross),
                'aggregator_sales_total' => ReportMath::money($aggregate->aggregator_sales_total),
                'cash_in_total' => ReportMath::money($aggregate->cash_in_total),
                'cash_out_total' => ReportMath::money($aggregate->cash_out_total),
                'expected_balance' => ReportMath::money($aggregate->expected_balance),
                'closing_balance' => ReportMath::money($aggregate->closing_balance),
                'total_variance' => ReportMath::money($aggregate->total_variance),
                'post_close_void_total' => ReportMath::money($postCloseTotal),
                'excluded_shift_counts' => $cashSummary['excluded_shift_counts'],
            ],
            'remote' => $remoteGroup,
            'shifts' => $list,
        ];
    }

    public function inventoryOverview(Outlet $outlet): array
    {
        $timezone = $outlet->timezone;
        $start = CarbonImmutable::now($timezone)->startOfDay()->utc();
        $end = $start->addDay();

        $lowStockQuery = OutletIngredient::query()
            ->where('outlet_id', $outlet->id)
            ->whereColumn('stock_qty', '<=', 'minimum_stock')
            ->whereHas('rawMaterial', fn ($query) => $query->where('is_active', true));

        $lowStock = (clone $lowStockQuery)
            ->with('rawMaterial.baseUnit')
            ->orderBy('stock_qty')
            ->limit(10)
            ->get();

        $movementCounts = DB::table('stock_movements')
            ->where('outlet_id', $outlet->id)
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->selectRaw('movement_type, COUNT(*) as total')
            ->groupBy('movement_type')
            ->pluck('total', 'movement_type');

        $types = ['PURCHASE_IN', 'BONUS_IN', 'SALE_OUT', 'SALE_REVERSAL', 'WASTE_OUT', 'MANUAL_OUT', 'MANUAL_ADJUST', 'REVERSAL'];
        $counts = [];

        foreach ($types as $type) {
            $counts[$type] = (int) ($movementCounts[$type] ?? 0);
        }

        return [
            'date' => CarbonImmutable::now($timezone)->format('Y-m-d'),
            'timezone' => $timezone,
            'active_raw_materials_count' => RawMaterial::query()->where('is_active', true)->count(),
            'low_stock_count' => (clone $lowStockQuery)->count(),
            'low_stock_materials' => $lowStock->map(fn (OutletIngredient $balance): array => [
                'raw_material_id' => (int) $balance->raw_material_id,
                'name' => $balance->rawMaterial?->name,
                'stock_qty' => BcMath::round((string) $balance->stock_qty, 4),
                'minimum_stock' => BcMath::round((string) $balance->minimum_stock, 4),
                'unit_code' => $balance->rawMaterial?->baseUnit?->code,
            ])->all(),
            'movements_today_counts' => $counts,
            'active_products_count' => Product::query()->where('is_active', true)->count(),
            'active_variants_count' => ProductVariant::query()
                ->where('is_active', true)
                ->whereHas('product', fn ($query) => $query->where('is_active', true))
                ->count(),
        ];
    }

    // ==========================================
    // EXPORT ITERATORS (streamed page by page)
    // ==========================================

    /**
     * @param  array<string, mixed>  $filters
     * @return \Generator<int, array<string, mixed>>
     */
    public function productExportRows(ReportDateRange $range, Outlet $outlet, array $filters = []): \Generator
    {
        $page = 1;

        do {
            $paginator = $this->products($range, $outlet, [...$filters, 'per_page' => 100, 'page' => $page]);

            foreach ($paginator->items() as $row) {
                yield $row;
            }

            $page++;
        } while ($page <= $paginator->lastPage());
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function productExportCount(ReportDateRange $range, Outlet $outlet, array $filters = []): int
    {
        return $this->products($range, $outlet, [...$filters, 'per_page' => 1])->total();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return \Generator<int, array<string, mixed>>
     */
    public function shiftExportRows(ReportDateRange $range, Outlet $outlet, array $filters = []): \Generator
    {
        $page = 1;

        do {
            $paginator = $this->shifts($range, $outlet, [...$filters, 'per_page' => 50, 'page' => $page])['shifts'];

            foreach ($paginator->items() as $row) {
                yield $row;
            }

            $page++;
        } while ($page <= $paginator->lastPage());
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function shiftExportCount(ReportDateRange $range, Outlet $outlet, array $filters = []): int
    {
        return $this->shifts($range, $outlet, [...$filters, 'per_page' => 1])['shifts']->total();
    }

    /**
     * @return array<string, mixed>
     */
    private function mapProductRow(object $row, string $groupBy): array
    {
        $costedNet = ReportMath::money($row->costed_net_proceeds);
        $costedHpp = ReportMath::money($row->costed_total_hpp);
        $marginAmount = bcsub($costedNet, $costedHpp, BcMath::SCALE);
        $lineCount = ReportMath::count($row->line_count);
        $costedLines = ReportMath::count($row->costed_line_count);
        $foodCost = ReportMath::percent($costedHpp, $costedNet);

        return [
            'group_id' => (int) $row->group_id,
            'group_by' => $groupBy === 'oi.product_id' ? 'product' : 'variant',
            'product_name' => $row->product_name,
            'variant_name' => $groupBy === 'oi.product_id' ? null : $row->variant_name,
            'sku' => $groupBy === 'oi.product_id' ? null : $row->sku,
            'quantity' => (int) $row->quantity,
            'subtotal' => ReportMath::money($row->subtotal),
            'line_count' => $lineCount,
            'costed_line_count' => $costedLines,
            'uncosted_line_count' => $lineCount - $costedLines,
            'hpp_coverage_percent' => $lineCount > 0 ? ReportMath::percent((string) $costedLines, (string) $lineCount) : null,
            'costed_net_proceeds' => $costedNet,
            'costed_total_hpp' => $costedHpp,
            'gross_margin_amount' => BcMath::round($marginAmount, BcMath::MONEY_SCALE),
            'food_cost_percent' => $foodCost,
            'gross_margin_percent' => $foodCost !== null ? bcsub('100', $foodCost, BcMath::MONEY_SCALE) : null,
        ];
    }

    /**
     * @param  array<int, array{count: int, total: string}>  $postClose
     * @return array<string, mixed>
     */
    private function mapShiftRow(object $row, array $postClose): array
    {
        return [
            'reconciliation_id' => (int) $row->reconciliation_id,
            'shift_id' => (int) $row->shift_id,
            'cashier_name' => $row->cashier_name,
            'reconciliation_type' => $row->reconciliation_type,
            'reconciliation_status' => $row->reconciliation_status,
            'opening_balance' => ReportMath::money($row->opening_balance),
            'cash_sales_gross' => ReportMath::money($row->cash_sales_gross),
            'aggregator_sales_total' => ReportMath::money($row->aggregator_sales_total),
            'cash_in_total' => ReportMath::money($row->cash_in_total),
            'cash_out_total' => ReportMath::money($row->cash_out_total),
            'expected_balance' => ReportMath::money($row->expected_balance),
            'closing_balance' => ReportMath::money($row->closing_balance),
            'variance' => ReportMath::money($row->variance),
            'variance_status' => bccomp((string) $row->variance, '0', 2) < 0 ? 'short' : (bccomp((string) $row->variance, '0', 2) > 0 ? 'over' : 'balanced'),
            'requires_variance_note' => (bool) $row->requires_variance_note,
            'post_close_void_count' => (int) ($postClose[$row->shift_id]['count'] ?? 0),
            'post_close_void_total' => ReportMath::money($postClose[$row->shift_id]['total'] ?? '0'),
            'shift_ended_at' => $row->shift_ended_at,
            'reconciled_at' => $row->reconciled_at,
        ];
    }

    // ==========================================
    // AGGREGATION HELPERS
    // ==========================================

    /**
     * @param  array<string, mixed>  $filters
     */
    private function activeOrders(CarbonImmutable $start, CarbonImmutable $end, int $outletId, array $filters = []): Builder
    {
        return DB::table('orders')
            ->where('outlet_id', $outletId)
            ->where('status', Order::STATUS_COMPLETED)
            ->where('completed_at', '>=', $start)
            ->where('completed_at', '<', $end)
            ->when(
                isset($filters['channel_id']) && $filters['channel_id'],
                fn (Builder $query) => $query->where('sales_channel_id', (int) $filters['channel_id']),
            );
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function aggregate(CarbonImmutable $start, CarbonImmutable $end, int $outletId, array $filters = []): object
    {
        return $this->activeOrders($start, $end, $outletId, $filters)
            ->selectRaw(
                'COUNT(*) as completed_order_count,
                 COALESCE(SUM(subtotal_amount), 0) as subtotal_amount,
                 COALESCE(SUM(service_charge_amount), 0) as service_charge_amount,
                 COALESCE(SUM(item_tax_amount), 0) as item_tax_amount,
                 COALESCE(SUM(service_charge_tax_amount), 0) as service_charge_tax_amount,
                 COALESCE(SUM(tax_amount), 0) as tax_amount,
                 COALESCE(SUM(rounding_amount), 0) as rounding_amount,
                 COALESCE(SUM(grand_total), 0) as grand_total,
                 COALESCE(SUM(commission_amount), 0) as commission_amount,
                 COALESCE(SUM(net_proceeds), 0) as net_proceeds,
                 COALESCE(SUM(merchant_payout_estimate), 0) as merchant_payout_estimate,
                 COALESCE(SUM(CASE WHEN '.self::COSTED.' THEN 1 ELSE 0 END), 0) as costed_order_count,
                 COALESCE(SUM(CASE WHEN hpp_status = \'not_applicable\' THEN 1 ELSE 0 END), 0) as not_applicable_order_count,
                 COALESCE(SUM(CASE WHEN '.self::COSTED.' THEN net_proceeds ELSE 0 END), 0) as costed_net_proceeds,
                 COALESCE(SUM(CASE WHEN '.self::COSTED.' THEN total_hpp_snapshot ELSE 0 END), 0) as costed_total_hpp'
            )
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function kpi(object $row): array
    {
        $completed = ReportMath::count($row->completed_order_count);
        $costed = ReportMath::count($row->costed_order_count);
        $grandTotal = ReportMath::money($row->grand_total);
        $costedNet = ReportMath::money($row->costed_net_proceeds);
        $costedHpp = ReportMath::money($row->costed_total_hpp);
        $marginAmount = bcsub($costedNet, $costedHpp, BcMath::SCALE);
        $foodCost = ReportMath::percent($costedHpp, $costedNet);

        return [
            'completed_order_count' => $completed,
            'subtotal_amount' => ReportMath::money($row->subtotal_amount),
            'service_charge_amount' => ReportMath::money($row->service_charge_amount),
            'item_tax_amount' => ReportMath::money($row->item_tax_amount),
            'service_charge_tax_amount' => ReportMath::money($row->service_charge_tax_amount),
            'tax_amount' => ReportMath::money($row->tax_amount),
            'rounding_amount' => ReportMath::money($row->rounding_amount),
            'grand_total' => $grandTotal,
            'commission_amount' => ReportMath::money($row->commission_amount),
            'net_proceeds' => ReportMath::money($row->net_proceeds),
            'merchant_payout_estimate' => ReportMath::money($row->merchant_payout_estimate),
            'rounding_total' => ReportMath::money($row->rounding_amount),
            'aov' => $completed > 0 ? BcMath::round(bcdiv($grandTotal, (string) $completed, BcMath::SCALE), BcMath::MONEY_SCALE) : null,
            'costed_order_count' => $costed,
            'uncosted_order_count' => $completed - $costed,
            'not_applicable_order_count' => ReportMath::count($row->not_applicable_order_count),
            'hpp_coverage_percent' => $completed > 0 ? ReportMath::percent((string) $costed, (string) $completed) : null,
            'costed_net_proceeds' => $costedNet,
            'costed_total_hpp' => $costedHpp,
            'gross_margin_amount' => BcMath::round($marginAmount, BcMath::MONEY_SCALE),
            'food_cost_percent' => $foodCost,
            'gross_margin_percent' => $foodCost !== null ? bcsub('100', $foodCost, BcMath::MONEY_SCALE) : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function voidCohort(ReportDateRange $range, int $outletId, array $filters = []): array
    {
        $row = DB::table('orders')
            ->where('outlet_id', $outletId)
            ->where('status', Order::STATUS_VOIDED)
            ->where('completed_at', '>=', $range->startUtc)
            ->where('completed_at', '<', $range->endUtc)
            ->when(
                isset($filters['channel_id']) && $filters['channel_id'],
                fn (Builder $query, mixed $channelId) => $query->where('sales_channel_id', (int) $channelId),
            )
            ->selectRaw('COUNT(*) as voided_count, COALESCE(SUM(grand_total), 0) as voided_total')
            ->first();

        return [
            'voided_cohort_count' => ReportMath::count($row->voided_count),
            'voided_cohort_total' => ReportMath::money($row->voided_total),
        ];
    }

    /**
     * @param  array<string, mixed>  $void
     */
    private function voidRate(object $aggregate, array $void): ?string
    {
        $denominator = bcadd((string) ReportMath::count($aggregate->completed_order_count), (string) $void['voided_cohort_count'], BcMath::SCALE);

        return ReportMath::percent((string) $void['voided_cohort_count'], $denominator);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    private function trend(ReportDateRange $range, int $outletId, array $filters = []): array
    {
        $granularity = $range->granularity;
        $timezone = $range->timezone;

        $rows = $this->activeOrders($range->startUtc, $range->endUtc, $outletId, $filters)
            ->selectRaw(
                // completed_at is stored as UTC in a timestamp-without-tz
                // column: interpret it as UTC, then convert to the outlet
                // zone before truncating to the local hour/day.
                "date_trunc(?, (completed_at AT TIME ZONE 'UTC') AT TIME ZONE ?) as bucket,
                 COUNT(*) as order_count,
                 COALESCE(SUM(grand_total), 0) as grand_total,
                 COALESCE(SUM(net_proceeds), 0) as net_proceeds",
                [$granularity, $timezone],
            )
            ->groupBy('bucket')
            ->orderBy('bucket')
            ->get()
            ->keyBy(fn (object $row): string => CarbonImmutable::parse((string) $row->bucket, $timezone)->format('Y-m-d H:00'));

        $slots = [];

        if ($granularity === 'hour') {
            $day = CarbonImmutable::parse($range->dateFrom, $timezone)->startOfDay();

            for ($hour = 0; $hour < 24; $hour++) {
                $slot = $day->setTime($hour, 0);
                $slots[$slot->format('Y-m-d H:00')] = $slot;
            }
        } else {
            $cursor = CarbonImmutable::parse($range->dateFrom, $timezone)->startOfDay();
            $last = CarbonImmutable::parse($range->dateTo, $timezone)->startOfDay();

            while ($cursor->lessThanOrEqualTo($last)) {
                $slots[$cursor->format('Y-m-d H:00')] = $cursor;
                $cursor = $cursor->addDay();
            }
        }

        $result = [];

        foreach ($slots as $key => $slot) {
            $row = $rows->get($key);

            $result[] = [
                'bucket' => $slot->toIso8601String(),
                'label' => $granularity === 'hour' ? $slot->format('H:00') : $slot->format('d M'),
                'order_count' => $row !== null ? (int) $row->order_count : 0,
                'grand_total' => $row !== null ? ReportMath::money($row->grand_total) : '0.00',
                'net_proceeds' => $row !== null ? ReportMath::money($row->net_proceeds) : '0.00',
            ];
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    private function channelBreakdown(CarbonImmutable $start, CarbonImmutable $end, int $outletId, array $filters = []): array
    {
        $rows = $this->activeOrders($start, $end, $outletId, $filters)
            ->groupBy('channel_code_snapshot', 'channel_name_snapshot', 'channel_type_snapshot')
            ->selectRaw(
                'channel_code_snapshot, channel_name_snapshot, channel_type_snapshot,
                 COUNT(*) as order_count,
                 COALESCE(SUM(grand_total), 0) as grand_total,
                 COALESCE(SUM(commission_amount), 0) as commission_amount,
                 COALESCE(SUM(net_proceeds), 0) as net_proceeds,
                 COALESCE(SUM(CASE WHEN '.self::COSTED.' THEN 1 ELSE 0 END), 0) as costed_order_count,
                 COALESCE(SUM(CASE WHEN '.self::COSTED.' THEN net_proceeds ELSE 0 END), 0) as costed_net_proceeds,
                 COALESCE(SUM(CASE WHEN '.self::COSTED.' THEN total_hpp_snapshot ELSE 0 END), 0) as costed_total_hpp'
            )
            ->orderByDesc('grand_total')
            ->get();

        return $rows->map(function (object $row): array {
            $orders = ReportMath::count($row->order_count);
            $costed = ReportMath::count($row->costed_order_count);
            $costedNet = ReportMath::money($row->costed_net_proceeds);
            $costedHpp = ReportMath::money($row->costed_total_hpp);

            return [
                'channel_code' => $row->channel_code_snapshot,
                'channel_name' => $row->channel_name_snapshot,
                'channel_type' => $row->channel_type_snapshot,
                'order_count' => $orders,
                'grand_total' => ReportMath::money($row->grand_total),
                'commission_amount' => ReportMath::money($row->commission_amount),
                'net_proceeds' => ReportMath::money($row->net_proceeds),
                'costed_order_count' => $costed,
                'hpp_coverage_percent' => $orders > 0 ? ReportMath::percent((string) $costed, (string) $orders) : null,
                'food_cost_percent' => ReportMath::percent($costedHpp, $costedNet),
            ];
        })->all();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    private function paymentMethodBreakdown(CarbonImmutable $start, CarbonImmutable $end, int $outletId, array $filters = []): array
    {
        $rows = DB::table('order_payments as p')
            ->join('orders as o', 'o.id', '=', 'p.order_id')
            ->where('o.outlet_id', $outletId)
            ->where('o.status', Order::STATUS_COMPLETED)
            ->where('o.completed_at', '>=', $start)
            ->where('o.completed_at', '<', $end)
            ->where('p.payment_status', OrderPayment::STATUS_CAPTURED)
            ->when(
                isset($filters['channel_id']) && $filters['channel_id'],
                fn (Builder $query) => $query->where('o.sales_channel_id', (int) $filters['channel_id']),
            )
            ->when(
                isset($filters['payment_method']) && $filters['payment_method'],
                fn (Builder $query) => $query->where('p.payment_method', (string) $filters['payment_method']),
            )
            ->groupBy('p.payment_method')
            ->groupByRaw("CASE WHEN p.payment_method IN ('va', 'ewallet', 'card_3ds') THEN 'remote' WHEN p.provider IN ('sandbox', 'midtrans') THEN 'gateway' ELSE 'manual' END")
            ->selectRaw(
                "p.payment_method,
                 CASE WHEN p.payment_method IN ('va', 'ewallet', 'card_3ds') THEN 'remote' WHEN p.provider IN ('sandbox', 'midtrans') THEN 'gateway' ELSE 'manual' END as provider_group,
                 COUNT(p.id) as tender_count,
                 COALESCE(SUM(p.amount), 0) as amount_total,
                 COALESCE(SUM(p.cash_received), 0) as cash_received,
                 COALESCE(SUM(p.change_amount), 0) as change_amount"
            )
            ->get();

        $voidedCounts = DB::table('order_payments as p')
            ->join('orders as o', 'o.id', '=', 'p.order_id')
            ->where('o.outlet_id', $outletId)
            ->where('o.status', Order::STATUS_VOIDED)
            ->where('o.completed_at', '>=', $start)
            ->where('o.completed_at', '<', $end)
            ->when(
                isset($filters['channel_id']) && $filters['channel_id'],
                fn (Builder $query) => $query->where('o.sales_channel_id', (int) $filters['channel_id']),
            )
            ->when(
                isset($filters['payment_method']) && $filters['payment_method'],
                fn (Builder $query) => $query->where('p.payment_method', (string) $filters['payment_method']),
            )
            ->groupBy('p.payment_method')
            ->groupByRaw("CASE WHEN p.payment_method IN ('va', 'ewallet', 'card_3ds') THEN 'remote' WHEN p.provider IN ('sandbox', 'midtrans') THEN 'gateway' ELSE 'manual' END")
            ->selectRaw(
                "p.payment_method,
                 CASE WHEN p.payment_method IN ('va', 'ewallet', 'card_3ds') THEN 'remote' WHEN p.provider IN ('sandbox', 'midtrans') THEN 'gateway' ELSE 'manual' END as provider_group,
                 COUNT(p.id) as voided_tender_count"
            )
            ->get();

        $voidedMap = [];

        foreach ($voidedCounts as $row) {
            $voidedMap[$row->payment_method.'|'.$row->provider_group] = (int) $row->voided_tender_count;
        }

        return $rows
            ->map(function (object $row) use ($voidedMap): array {
                $method = (string) $row->payment_method;
                $providerGroup = (string) $row->provider_group;
                $displayMethod = $method === OrderPayment::METHOD_QRIS
                    ? ($providerGroup === 'gateway' ? 'qris_gateway' : 'qris_manual')
                    : $method;

                return [
                    'payment_method' => $displayMethod,
                    'source_payment_method' => $method,
                    'provider_group' => $providerGroup,
                    'tender_count' => ReportMath::count($row->tender_count),
                    'amount_total' => ReportMath::money($row->amount_total),
                    'voided_tender_count' => $voidedMap[$method.'|'.$providerGroup] ?? 0,
                    'cash_received' => ReportMath::money($row->cash_received),
                    'change_amount' => ReportMath::money($row->change_amount),
                ];
            })
            ->all();
    }

    /**
     * Two non-negative payment perspectives (PRD-SR-PAY-003 §8.2):
     * 1. Order/Revenue view from order_payments on completed orders.
     * 2. Gateway cashflow/intent cohort view from payment_intents.
     * Plus the informative period refund cashflow total.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function paymentViews(CarbonImmutable $start, CarbonImmutable $end, int $outletId, array $filters = []): array
    {
        $orderFilters = function (Builder $query) use ($outletId, $start, $end, $filters): void {
            $query->join('orders as o', 'o.id', '=', 'p.order_id')
                ->where('o.outlet_id', $outletId)
                ->where('o.status', Order::STATUS_COMPLETED)
                ->where('o.completed_at', '>=', $start)
                ->where('o.completed_at', '<', $end)
                ->where('p.payment_status', OrderPayment::STATUS_CAPTURED)
                ->when(
                    isset($filters['channel_id']) && $filters['channel_id'],
                    fn (Builder $inner) => $inner->where('o.sales_channel_id', (int) $filters['channel_id']),
                )
                ->when(
                    isset($filters['payment_method']) && $filters['payment_method'],
                    fn (Builder $inner) => $inner->where('p.payment_method', (string) $filters['payment_method']),
                );
        };

        $orderTotalsQuery = DB::table('order_payments as p');
        $orderFilters($orderTotalsQuery);
        $orderTotals = $orderTotalsQuery
            ->selectRaw(
                'COALESCE(SUM(p.amount), 0) as gross,
                 COALESCE(SUM(p.mdr_amount), 0) as mdr_estimated'
            )
            ->first();

        $orderRefunds = DB::table('payment_refunds as r')
            ->join('orders as o', 'o.id', '=', 'r.order_id')
            ->whereNotNull('r.order_id')
            ->where('r.outlet_id', $outletId)
            ->where('o.outlet_id', $outletId)
            ->where('o.status', Order::STATUS_COMPLETED)
            ->where('o.completed_at', '>=', $start)
            ->where('o.completed_at', '<', $end)
            ->when(
                isset($filters['channel_id']) && $filters['channel_id'],
                fn (Builder $query) => $query->where('o.sales_channel_id', (int) $filters['channel_id']),
            )
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN r.status = 'succeeded' THEN r.amount ELSE 0 END), 0) as succeeded_total,
                 COALESCE(SUM(CASE WHEN r.status IN ('requested', 'processing', 'manual_refund_required') THEN r.amount ELSE 0 END), 0) as outstanding_total"
            )
            ->first();

        $reconciledQuery = DB::table('order_payments as p');
        $orderFilters($reconciledQuery);
        $reconciled = $reconciledQuery
            ->join('payment_intents as pi', 'pi.id', '=', 'p.payment_intent_id')
            ->whereNotNull('p.payment_intent_id')
            ->whereNotNull('pi.actual_mdr_amount')
            ->selectRaw('COUNT(pi.id) as reconciled_count, COALESCE(SUM(pi.actual_mdr_amount), 0) as actual_mdr_total')
            ->first();

        $gross = ReportMath::money($orderTotals->gross ?? '0');
        $estimatedMdr = ReportMath::money($orderTotals->mdr_estimated ?? '0');
        $refundSucceeded = ReportMath::money($orderRefunds->succeeded_total ?? '0');
        $refundOutstanding = ReportMath::money($orderRefunds->outstanding_total ?? '0');
        $netCollected = bcsub($gross, $refundSucceeded, BcMath::SCALE);
        $netAfterMdr = bcsub($netCollected, $estimatedMdr, BcMath::SCALE);
        $reconciledCount = (int) ($reconciled->reconciled_count ?? 0);

        $intents = DB::table('payment_intents')
            ->where('outlet_id', $outletId)
            ->whereIn('status', [
                PaymentIntent::STATUS_CAPTURED,
                PaymentIntent::STATUS_SETTLED,
                PaymentIntent::STATUS_CAPTURED_UNSETTLED,
            ])
            ->where('captured_at', '>=', $start)
            ->where('captured_at', '<', $end)
            ->selectRaw(
                "COALESCE(SUM(captured_amount), 0) as gross_captured,
                 COALESCE(SUM(CASE WHEN status = 'captured' THEN captured_amount ELSE 0 END), 0) as in_flight_total,
                 COALESCE(SUM(CASE WHEN status = 'captured_unsettled' THEN captured_amount ELSE 0 END), 0) as unsettled_total"
            )
            ->first();

        $intentRefunds = DB::table('payment_refunds as r')
            ->join('payment_intents as pi', 'pi.id', '=', 'r.payment_intent_id')
            ->where('pi.outlet_id', $outletId)
            ->whereIn('pi.status', [
                PaymentIntent::STATUS_CAPTURED,
                PaymentIntent::STATUS_SETTLED,
                PaymentIntent::STATUS_CAPTURED_UNSETTLED,
            ])
            ->where('pi.captured_at', '>=', $start)
            ->where('pi.captured_at', '<', $end)
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN r.status = 'succeeded' THEN r.amount ELSE 0 END), 0) as succeeded_total,
                 COALESCE(SUM(CASE WHEN r.status IN ('requested', 'processing', 'manual_refund_required') THEN r.amount ELSE 0 END), 0) as outstanding_total,
                 COALESCE(SUM(CASE WHEN r.status = 'succeeded' AND pi.status = 'captured_unsettled' THEN r.amount ELSE 0 END), 0) as unsettled_refunded_total"
            )
            ->first();

        $intentGross = ReportMath::money($intents->gross_captured ?? '0');
        $intentRefundSucceeded = ReportMath::money($intentRefunds->succeeded_total ?? '0');
        $intentRefundOutstanding = ReportMath::money($intentRefunds->outstanding_total ?? '0');
        $intentNetCollected = bcsub($intentGross, $intentRefundSucceeded, BcMath::SCALE);
        $unsettledTotal = ReportMath::money($intents->unsettled_total ?? '0');
        $unsettledRefunded = ReportMath::money($intentRefunds->unsettled_refunded_total ?? '0');
        $unsettledHolding = bcsub($unsettledTotal, $unsettledRefunded, BcMath::SCALE);

        $periodRefundSucceeded = DB::table('payment_refunds')
            ->where('outlet_id', $outletId)
            ->where('status', PaymentRefund::STATUS_SUCCEEDED)
            ->whereRaw(
                'COALESCE(manual_settled_at, succeeded_at) >= ? AND COALESCE(manual_settled_at, succeeded_at) < ?',
                [$start, $end],
            )
            ->selectRaw('COALESCE(SUM(amount), 0) as total')
            ->value('total');

        return [
            'order_revenue' => [
                'order_gross_captured' => $gross,
                'order_refund_succeeded_total' => $refundSucceeded,
                'order_refund_outstanding_total' => $refundOutstanding,
                'order_net_collected' => BcMath::round($netCollected, BcMath::MONEY_SCALE),
                'mdr_estimated_total' => $estimatedMdr,
                'net_after_estimated_mdr' => BcMath::round($netAfterMdr, BcMath::MONEY_SCALE),
                'reconciled_actual_mdr_total' => $reconciledCount > 0
                    ? ReportMath::money($reconciled->actual_mdr_total ?? '0')
                    : null,
            ],
            'gateway_cashflow' => [
                'intent_gross_captured' => $intentGross,
                'captured_in_flight_total' => ReportMath::money($intents->in_flight_total ?? '0'),
                'unsettled_captured_total' => $unsettledTotal,
                'intent_refund_succeeded_total' => $intentRefundSucceeded,
                'intent_refund_outstanding_total' => $intentRefundOutstanding,
                'intent_net_collected' => BcMath::round($intentNetCollected, BcMath::MONEY_SCALE),
                'unsettled_net_holding_total' => BcMath::round($unsettledHolding, BcMath::MONEY_SCALE),
            ],
            'period_refund_succeeded_total' => ReportMath::money($periodRefundSucceeded ?? '0'),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    private function topVariants(CarbonImmutable $start, CarbonImmutable $end, int $outletId, array $filters = []): array
    {
        return $this->saleLineSource($outletId, $start, $end)
            ->whereNotNull('oi.product_variant_id')
            ->when(
                isset($filters['channel_id']) && $filters['channel_id'],
                fn (Builder $query) => $query->where('oi.sales_channel_id', (int) $filters['channel_id']),
            )
            ->groupBy('oi.product_variant_id')
            ->selectRaw(
                'oi.product_variant_id,
                 MAX(oi.product_name_snapshot) as product_name,
                 MAX(oi.variant_name_snapshot) as variant_name,
                 SUM(oi.quantity) as quantity,
                 COALESCE(SUM(oi.line_subtotal), 0) as subtotal'
            )
            ->orderByDesc('quantity')
            ->limit(5)
            ->get()
            ->map(fn (object $row): array => [
                'product_variant_id' => (int) $row->product_variant_id,
                'product_name' => $row->product_name,
                'variant_name' => $row->variant_name,
                'quantity' => (int) $row->quantity,
                'subtotal' => ReportMath::money($row->subtotal),
            ])
            ->all();
    }

    /**
     * Canonical sale lines: regular order_items (excluding synthetic equal
     * split rows) plus the parent bill's fired items once for an equal split
     * group after every share is settled.
     */
    private function saleLineSource(int $outletId, CarbonImmutable $start, CarbonImmutable $end): Builder
    {
        $normal = DB::table('order_items as oi')
            ->join('orders as o', 'o.id', '=', 'oi.order_id')
            ->where('o.outlet_id', $outletId)
            ->where('o.status', Order::STATUS_COMPLETED)
            ->where('o.completed_at', '>=', $start)
            ->where('o.completed_at', '<', $end)
            ->where('oi.is_equal_split_synthetic', false)
            ->selectRaw(
                'oi.id as line_id, oi.order_id, oi.product_id, oi.product_variant_id,
                 oi.product_name_snapshot, oi.variant_name_snapshot, oi.sku_snapshot,
                 oi.quantity, oi.line_subtotal, oi.hpp_status, oi.line_hpp_snapshot,
                 o.commission_percent_snapshot, o.sales_channel_id, o.completed_at'
            );

        $canonical = DB::table('open_bills as parent')
            ->join('open_bills as last_share', function ($join): void {
                $join->on('last_share.equal_split_parent_bill_id', '=', 'parent.id')
                    ->whereColumn('last_share.equal_split_index', 'parent.equal_split_count');
            })
            ->join('orders as o', 'o.id', '=', 'last_share.settled_order_id')
            ->join('open_bill_items as oi', 'oi.open_bill_id', '=', 'parent.id')
            ->where('parent.outlet_id', $outletId)
            ->where('parent.status', OpenBill::STATUS_SPLIT)
            ->where('last_share.status', 'settled')
            ->where('o.status', Order::STATUS_COMPLETED)
            ->where('o.completed_at', '>=', $start)
            ->where('o.completed_at', '<', $end)
            ->where('oi.status', OpenBillItem::STATUS_FIRED)
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('open_bills as remaining')
                    ->whereColumn('remaining.equal_split_parent_bill_id', 'parent.id')
                    ->where('remaining.status', '<>', 'settled');
            })
            ->selectRaw(
                "oi.id as line_id, o.id as order_id, oi.product_id, oi.product_variant_id,
                 oi.product_name_snapshot, oi.variant_name_snapshot, oi.sku_snapshot,
                 oi.quantity, oi.line_subtotal_snapshot as line_subtotal,
                 'not_applicable' as hpp_status, NULL::numeric as line_hpp_snapshot,
                 o.commission_percent_snapshot, o.sales_channel_id, o.completed_at"
            );

        return DB::query()->fromSub($normal->unionAll($canonical), 'oi');
    }

    /**
     * @return array<string, mixed>
     */
    private function cashSummary(ReportDateRange $range, int $outletId): array
    {
        $reconciled = DB::table('cashier_shift_reconciliations')
            ->where('outlet_id', $outletId)
            ->where('shift_ended_at', '>=', $range->startUtc)
            ->where('shift_ended_at', '<', $range->endUtc)
            ->selectRaw(
                'COUNT(*) as reconciled_shift_count,
                 COALESCE(SUM(variance), 0) as total_variance,
                 COALESCE(SUM(CASE WHEN variance < 0 THEN 1 ELSE 0 END), 0) as short_count,
                 COALESCE(SUM(CASE WHEN variance > 0 THEN 1 ELSE 0 END), 0) as over_count,
                 COALESCE(SUM(CASE WHEN variance = 0 THEN 1 ELSE 0 END), 0) as balanced_count'
            )
            ->first();

        $excluded = DB::table('cashier_shifts')
            ->where('outlet_id', $outletId)
            ->where(function (Builder $query) use ($range): void {
                $query->where(function (Builder $inner) use ($range): void {
                    $inner->whereIn('reconciliation_status', ['pending_count', 'legacy_unreconciled'])
                        ->where('ended_at', '>=', $range->startUtc)
                        ->where('ended_at', '<', $range->endUtc);
                })->orWhere(function (Builder $inner) use ($range): void {
                    $inner->where('status', 'open')
                        ->where('started_at', '<', $range->endUtc);
                });
            })
            ->selectRaw('reconciliation_status, COUNT(*) as total')
            ->groupBy('reconciliation_status')
            ->pluck('total', 'reconciliation_status');

        return [
            'reconciled_shift_count' => ReportMath::count($reconciled->reconciled_shift_count),
            'balanced_count' => ReportMath::count($reconciled->balanced_count),
            'short_count' => ReportMath::count($reconciled->short_count),
            'over_count' => ReportMath::count($reconciled->over_count),
            'total_variance' => ReportMath::money($reconciled->total_variance),
            'excluded_shift_counts' => [
                'open' => (int) ($excluded['open'] ?? 0),
                'pending_count' => (int) ($excluded['pending_count'] ?? 0),
                'legacy_unreconciled' => (int) ($excluded['legacy_unreconciled'] ?? 0),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $postCloseToday
     * @return array<string, mixed>
     */
    private function alerts(ReportDateRange $range, int $outletId, array $postCloseToday): array
    {
        $uncosted = DB::table('orders')
            ->where('outlet_id', $outletId)
            ->where('status', Order::STATUS_COMPLETED)
            ->where('completed_at', '>=', $range->startUtc)
            ->where('completed_at', '<', $range->endUtc)
            ->whereIn('hpp_status', ['incomplete', 'missing_recipe'])
            ->count();

        $pending = CashierShift::query()
            ->where('outlet_id', $outletId)
            ->where('reconciliation_status', CashierShift::RECONCILIATION_PENDING_COUNT)
            ->count();

        $unnoted = DB::table('cashier_shift_reconciliations as r')
            ->where('r.outlet_id', $outletId)
            ->where('r.requires_variance_note', true)
            ->whereNotExists(fn (Builder $query) => $query
                ->select(DB::raw(1))
                ->from('cashier_shift_reconciliation_notes as n')
                ->whereColumn('n.cashier_shift_reconciliation_id', 'r.id'))
            ->count();

        $lowStock = OutletIngredient::query()
            ->where('outlet_id', $outletId)
            ->whereColumn('stock_qty', '<=', 'minimum_stock')
            ->whereHas('rawMaterial', fn ($query) => $query->where('is_active', true))
            ->count();

        return [
            'uncosted_orders_count' => $uncosted,
            'post_close_voids_today_count' => $postCloseToday['void_count'],
            'post_close_voids_today_total' => $postCloseToday['cash_total'],
            'pending_count_shifts' => $pending,
            'unnoted_variance_shifts' => $unnoted,
            'low_stock_materials_count' => $lowStock,
        ];
    }

    /**
     * @return array{void_count: int, cash_total: string, aggregator_total: string}
     */
    private function postCloseVoidActivity(ReportDateRange $range, int $outletId): array
    {
        return $this->postCloseVoidBetween($outletId, $range->startUtc, $range->endUtc);
    }

    /**
     * @return array{void_count: int, cash_total: string, aggregator_total: string}
     */
    private function postCloseVoidBetween(int $outletId, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $orderIds = DB::table('orders')
            ->leftJoin('cashier_shifts', 'cashier_shifts.id', '=', 'orders.cashier_shift_id')
            ->where('orders.outlet_id', $outletId)
            ->where('orders.status', Order::STATUS_VOIDED)
            ->where('orders.voided_at', '>=', $start)
            ->where('orders.voided_at', '<', $end)
            ->whereNotNull('cashier_shifts.ended_at')
            ->whereColumn('orders.voided_at', '>', 'cashier_shifts.ended_at')
            ->pluck('orders.id');

        $cash = '0';
        $aggregator = '0';

        if ($orderIds->isNotEmpty()) {
            $payments = DB::table('order_payments')
                ->whereIn('order_id', $orderIds)
                ->selectRaw('payment_method, COALESCE(SUM(amount), 0) as total')
                ->groupBy('payment_method')
                ->pluck('total', 'payment_method');

            $cash = ReportMath::money($payments['cash'] ?? '0');
            $aggregator = ReportMath::money($payments['external_aggregator'] ?? '0');
        }

        return [
            'void_count' => $orderIds->count(),
            'cash_total' => $cash,
            'aggregator_total' => $aggregator,
        ];
    }

    /**
     * @param  list<int>  $shiftIds
     * @return array<int, array{count: int, total: string}>
     */
    private function postCloseTotalsForShifts(array $shiftIds): array
    {
        if ($shiftIds === []) {
            return [];
        }

        return DB::table('orders as o')
            ->leftJoin('cashier_shifts as cs', 'cs.id', '=', 'o.cashier_shift_id')
            ->whereIn('o.cashier_shift_id', $shiftIds)
            ->whereNotNull('o.voided_at')
            ->whereColumn('o.voided_at', '>', 'cs.ended_at')
            ->selectRaw('o.cashier_shift_id, COUNT(*) as total, COALESCE(SUM(o.grand_total), 0) as amount')
            ->groupBy('o.cashier_shift_id')
            ->get()
            ->mapWithKeys(fn (object $row): array => [
                (int) $row->cashier_shift_id => ['count' => (int) $row->total, 'total' => (string) $row->amount],
            ])
            ->all();
    }

    private function targetFoodCost(int $outletId): ?string
    {
        $value = DB::table('outlet_catalog_settings')->where('outlet_id', $outletId)->value('target_food_cost_percent');

        return $value !== null ? ReportMath::money($value) : null;
    }

    /**
     * Resolve a category and its direct children (2-level tree).
     *
     * @return list<int>
     */
    private function categoryIds(?int $categoryId): array
    {
        if ($categoryId === null) {
            return [];
        }

        return ProductCategory::query()
            ->whereKey($categoryId)
            ->orWhere('parent_id', $categoryId)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }
}
