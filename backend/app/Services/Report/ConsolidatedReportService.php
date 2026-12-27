<?php

declare(strict_types=1);

namespace App\Services\Report;

use App\DTOs\Report\ReportDateRange;
use App\Enums\Role;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\StockTransfer;
use App\Models\User;
use App\Services\OutletAccessService;
use App\Support\BcMath;
use App\Support\ReportMath;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Timezone-aware multi-outlet consolidated reports (PRD-SR-MOU-002).
 *
 * Each outlet window is resolved as a half-open UTC interval from its local
 * calendar day (or a single reference timezone). Ratios are always recomputed
 * from summed numerators/denominators, never averaged across outlets.
 */
final class ConsolidatedReportService
{
    public const EXPORT_LIMIT = 10000;

    private const COSTED = "hpp_status IN ('complete','not_applicable') AND total_hpp_snapshot IS NOT NULL";

    private const SALES_SUM_KEYS = [
        'completed_order_count',
        'subtotal_amount',
        'service_charge_amount',
        'item_tax_amount',
        'service_charge_tax_amount',
        'tax_amount',
        'rounding_amount',
        'grand_total',
        'commission_amount',
        'net_proceeds',
        'merchant_payout_estimate',
        'costed_order_count',
        'not_applicable_order_count',
        'costed_net_proceeds',
        'costed_total_hpp',
    ];

    public function __construct(
        private readonly ReportDateRangeResolver $ranges,
        private readonly OutletAccessService $access,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function sales(User $user, array $filters): array
    {
        $scope = $this->resolveScope($user, $filters);
        $withValues = $this->withValues($user);

        $byOutlet = [];
        $totalSums = $this->emptySalesSums();
        $trend = [];

        foreach ($scope['outlets'] as $entry) {
            /** @var Outlet $outlet */
            $outlet = $entry['outlet'];
            /** @var ReportDateRange $range */
            $range = $entry['range'];
            $sums = $this->salesAggregate($range, (int) $outlet->id);

            foreach (self::SALES_SUM_KEYS as $key) {
                $totalSums[$key] = $this->addNumeric($totalSums[$key], $sums[$key]);
            }

            $byOutlet[] = [
                'outlet_id' => (int) $outlet->id,
                'outlet_code' => (string) $outlet->code,
                'outlet_name' => (string) $outlet->name,
                'timezone' => $entry['timezone'],
                'is_active' => (bool) $outlet->is_active,
                'date_from' => $range->dateFrom,
                'date_to' => $range->dateTo,
                'window_start_utc' => $entry['window_start_utc'],
                'window_end_utc' => $entry['window_end_utc'],
                ...$this->salesSummary($sums),
            ];

            foreach ($this->salesTrend($range, (int) $outlet->id) as $row) {
                $date = (string) $row->local_date;

                if (! isset($trend[$date])) {
                    $trend[$date] = [
                        'date' => $date,
                        'completed_order_count' => 0,
                        'grand_total' => '0.00',
                        'net_proceeds' => '0.00',
                    ];
                }

                $trend[$date]['completed_order_count'] += (int) $row->completed_order_count;
                $trend[$date]['grand_total'] = ReportMath::money(bcadd($trend[$date]['grand_total'], (string) $row->grand_total, BcMath::SCALE));
                $trend[$date]['net_proceeds'] = ReportMath::money(bcadd($trend[$date]['net_proceeds'], (string) $row->net_proceeds, BcMath::SCALE));
            }
        }

        ksort($trend);

        return [
            'period' => $this->period($scope),
            'meta' => $this->meta($scope, $filters),
            'data' => [
                'summary' => $this->salesSummary($totalSums),
                'by_outlet' => $byOutlet,
                'trend' => array_values($trend),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function inventory(User $user, array $filters): array
    {
        $scope = $this->resolveScope($user, $filters);
        $withValues = $this->withValues($user);
        $selectedIds = array_map(static fn (array $entry): int => (int) $entry['outlet']->id, $scope['outlets']);

        $transferRows = $this->activeTransferRows($selectedIds);
        $byOutlet = [];
        $summary = [
            'outlet_count' => count($selectedIds),
            'inventory_qty' => '0.0000',
            'movement_count' => '0',
            'net_qty_change' => '0.0000',
            'inbound_qty' => '0.0000',
            'outbound_qty' => '0.0000',
            'transfer_in_qty' => '0.0000',
            'transfer_out_qty' => '0.0000',
            'transfer_return_qty' => '0.0000',
            'active_transfer_count' => count($transferRows),
            'active_transfer_item_count' => array_sum(array_map(static fn (array $row): int => $row['item_count'], $transferRows)),
            'active_in_transit_qty' => '0.0000',
        ];

        if ($withValues) {
            $summary['outlet_inventory_value'] = '0.00';
            $summary['net_value_change'] = '0.00';
            $summary['unvalued_movements_count'] = '0';
        }

        $companyTotals = $this->emptyTransferTotals();

        foreach ($transferRows as $row) {
            $companyTotals = $this->accumulateTransferTotals($companyTotals, $row['items']);
        }

        $summary['active_in_transit_qty'] = $companyTotals['qty'];

        if ($withValues) {
            $summary['in_transit_value'] = $this->transferValue($companyTotals);
            $summary['in_transit_valued_item_count'] = $companyTotals['valued_item_count'];
            $summary['in_transit_unvalued_item_count'] = $companyTotals['unvalued_item_count'];
            $summary['has_unvalued_in_transit'] = $companyTotals['unvalued_item_count'] > 0;
        }

        foreach ($scope['outlets'] as $entry) {
            /** @var Outlet $outlet */
            $outlet = $entry['outlet'];
            /** @var ReportDateRange $range */
            $range = $entry['range'];
            $outletId = (int) $outlet->id;

            $balances = DB::table('outlet_ingredients')
                ->where('outlet_id', $outletId)
                ->selectRaw(
                    'COUNT(*) AS material_count,
                     COALESCE(SUM(stock_qty), 0) AS inventory_qty,
                     COALESCE(SUM(inventory_value), 0) AS outlet_inventory_value'
                )
                ->first();

            $movements = $this->inventoryMovements($range, $outletId);

            $outRow = [
                'outlet_id' => $outletId,
                'outlet_code' => (string) $outlet->code,
                'outlet_name' => (string) $outlet->name,
                'timezone' => $entry['timezone'],
                'is_active' => (bool) $outlet->is_active,
                'date_from' => $range->dateFrom,
                'date_to' => $range->dateTo,
                'window_start_utc' => $entry['window_start_utc'],
                'window_end_utc' => $entry['window_end_utc'],
                'material_count' => (int) $balances->material_count,
                'inventory_qty' => BcMath::round((string) ($balances->inventory_qty ?? '0')),
                'movement_count' => ReportMath::count($movements->movement_count),
                'net_qty_change' => BcMath::round((string) ($movements->net_qty_change ?? '0')),
                'inbound_qty' => BcMath::round((string) ($movements->inbound_qty ?? '0')),
                'outbound_qty' => BcMath::round((string) ($movements->outbound_qty ?? '0')),
                'transfer_in_qty' => BcMath::round((string) ($movements->transfer_in_qty ?? '0')),
                'transfer_out_qty' => BcMath::round((string) ($movements->transfer_out_qty ?? '0')),
                'transfer_return_qty' => BcMath::round((string) ($movements->transfer_return_qty ?? '0')),
            ];

            $outTransfers = array_values(array_filter(
                $transferRows,
                static fn (array $row): bool => $row['source_outlet_id'] === $outletId
            ));
            $inTransfers = array_values(array_filter(
                $transferRows,
                static fn (array $row): bool => $row['destination_outlet_id'] === $outletId
            ));
            $outTotals = $this->emptyTransferTotals();
            foreach ($outTransfers as $row) {
                $outTotals = $this->accumulateTransferTotals($outTotals, $row['items']);
            }
            $inTotals = $this->emptyTransferTotals();
            foreach ($inTransfers as $row) {
                $inTotals = $this->accumulateTransferTotals($inTotals, $row['items']);
            }

            $outRow['in_transit_out_count'] = count($outTransfers);
            $outRow['in_transit_in_count'] = count($inTransfers);
            $outRow['in_transit_out_qty'] = $outTotals['qty'];
            $outRow['in_transit_in_qty'] = $inTotals['qty'];

            if ($withValues) {
                $outRow['outlet_inventory_value'] = ReportMath::money($balances->outlet_inventory_value ?? '0');
                $outRow['net_value_change'] = $this->cashValueDelta($movements->valued_value_delta ?? '0');
                $outRow['unvalued_movements_count'] = ReportMath::count($movements->unvalued_movements_count);
                $outRow['in_transit_out_value'] = $this->transferValue($outTotals);
                $outRow['in_transit_in_value'] = $this->transferValue($inTotals);
                $outRow['in_transit_out_unvalued_item_count'] = $outTotals['unvalued_item_count'];
                $outRow['in_transit_in_unvalued_item_count'] = $inTotals['unvalued_item_count'];
            }

            $byOutlet[] = $outRow;

            $summary['inventory_qty'] = $this->addQty($summary['inventory_qty'], $outRow['inventory_qty']);
            $summary['movement_count'] = (string) ((int) $summary['movement_count'] + $outRow['movement_count']);
            $summary['net_qty_change'] = $this->addQty($summary['net_qty_change'], $outRow['net_qty_change']);
            $summary['inbound_qty'] = $this->addQty($summary['inbound_qty'], $outRow['inbound_qty']);
            $summary['outbound_qty'] = $this->addQty($summary['outbound_qty'], $outRow['outbound_qty']);
            $summary['transfer_in_qty'] = $this->addQty($summary['transfer_in_qty'], $outRow['transfer_in_qty']);
            $summary['transfer_out_qty'] = $this->addQty($summary['transfer_out_qty'], $outRow['transfer_out_qty']);
            $summary['transfer_return_qty'] = $this->addQty($summary['transfer_return_qty'], $outRow['transfer_return_qty']);

            if ($withValues) {
                $summary['outlet_inventory_value'] = ReportMath::money(bcadd($summary['outlet_inventory_value'], $outRow['outlet_inventory_value'], BcMath::SCALE));
                $summary['net_value_change'] = ReportMath::money(bcadd($summary['net_value_change'], $outRow['net_value_change'], BcMath::SCALE));
                $summary['unvalued_movements_count'] = (string) ((int) $summary['unvalued_movements_count'] + $outRow['unvalued_movements_count']);
            }
        }

        if ($withValues) {
            $summary['total_company_inventory_value'] = $summary['in_transit_value'] === null
                ? null
                : ReportMath::money(bcadd($summary['outlet_inventory_value'], $summary['in_transit_value'], BcMath::SCALE));
        }

        return [
            'period' => $this->period($scope),
            'meta' => $this->meta($scope, $filters),
            'data' => [
                'summary' => $summary,
                'by_outlet' => $byOutlet,
                'active_transfers' => array_map(
                    fn (array $row): array => $this->transferResponse($row, $withValues),
                    $transferRows
                ),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{date_from: string, date_to: string, headers: list<string>, rows: list<array<string, mixed>>, text_columns: list<string>}
     */
    public function salesExport(User $user, array $filters): array
    {
        $report = $this->sales($user, $filters);
        $headers = [
            'outlet_code', 'outlet_name', 'timezone', 'date_from', 'date_to',
            'window_start_utc', 'window_end_utc', 'completed_order_count',
            'grand_total', 'net_proceeds', 'costed_order_count', 'uncosted_order_count',
            'costed_net_proceeds', 'costed_total_hpp', 'gross_margin_amount',
            'gross_margin_pct', 'food_cost_pct', 'aov_total',
        ];
        $rows = [];

        foreach ($report['data']['by_outlet'] as $row) {
            $rows[] = $this->salesExportRow($row);
        }

        $summary = $report['data']['summary'];
        $rows[] = [
            'outlet_code' => 'TOTAL',
            'outlet_name' => 'Konsolidasi',
            'timezone' => $report['period']['tz_mode'] === 'reference_tz'
                ? (string) ($report['period']['reference_timezone'] ?? '')
                : 'outlet_local',
            'date_from' => (string) ($report['period']['date_from'] ?? ''),
            'date_to' => (string) ($report['period']['date_to'] ?? ''),
            'window_start_utc' => '',
            'window_end_utc' => '',
            'completed_order_count' => $summary['completed_order_count'],
            'grand_total' => $summary['grand_total'],
            'net_proceeds' => $summary['net_proceeds'],
            'costed_order_count' => $summary['costed_order_count'],
            'uncosted_order_count' => $summary['uncosted_order_count'],
            'costed_net_proceeds' => $summary['costed_net_proceeds'],
            'costed_total_hpp' => $summary['costed_total_hpp'],
            'gross_margin_amount' => $summary['gross_margin_amount'],
            'gross_margin_pct' => $summary['gross_margin_pct'],
            'food_cost_pct' => $summary['food_cost_pct'],
            'aov_total' => $summary['aov_total'],
        ];

        return [
            'date_from' => $report['period']['date_from'],
            'date_to' => $report['period']['date_to'],
            'headers' => $headers,
            'rows' => $rows,
            'text_columns' => ['outlet_code', 'outlet_name', 'timezone'],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{date_from: string, date_to: string, headers: list<string>, rows: list<array<string, mixed>>, text_columns: list<string>}
     */
    public function inventoryExport(User $user, array $filters): array
    {
        $report = $this->inventory($user, $filters);
        $withValues = $this->withValues($user);
        $headers = [
            'outlet_code', 'outlet_name', 'timezone', 'date_from', 'date_to',
            'window_start_utc', 'window_end_utc', 'material_count', 'inventory_qty',
            'movement_count', 'net_qty_change', 'inbound_qty', 'outbound_qty',
            'transfer_in_qty', 'transfer_out_qty', 'transfer_return_qty',
            'in_transit_out_count', 'in_transit_in_count', 'in_transit_out_qty',
            'in_transit_in_qty',
        ];

        if ($withValues) {
            $headers = [
                ...$headers,
                'outlet_inventory_value', 'net_value_change', 'unvalued_movements_count',
                'in_transit_out_value', 'in_transit_in_value',
            ];
        }

        $rows = [];

        foreach ($report['data']['by_outlet'] as $row) {
            $exportRow = [];

            foreach ($headers as $header) {
                $exportRow[$header] = $row[$header] ?? '';
            }

            $rows[] = $exportRow;
        }

        $summary = $report['data']['summary'];
        $total = [
            'outlet_code' => 'TOTAL',
            'outlet_name' => 'Konsolidasi',
            'timezone' => $report['period']['tz_mode'] === 'reference_tz'
                ? (string) ($report['period']['reference_timezone'] ?? '')
                : 'outlet_local',
            'date_from' => (string) ($report['period']['date_from'] ?? ''),
            'date_to' => (string) ($report['period']['date_to'] ?? ''),
            'window_start_utc' => '',
            'window_end_utc' => '',
            'material_count' => '',
            'inventory_qty' => $summary['inventory_qty'],
            'movement_count' => $summary['movement_count'],
            'net_qty_change' => $summary['net_qty_change'],
            'inbound_qty' => $summary['inbound_qty'],
            'outbound_qty' => $summary['outbound_qty'],
            'transfer_in_qty' => $summary['transfer_in_qty'],
            'transfer_out_qty' => $summary['transfer_out_qty'],
            'transfer_return_qty' => $summary['transfer_return_qty'],
            'in_transit_out_count' => '',
            'in_transit_in_count' => '',
            'in_transit_out_qty' => '',
            'in_transit_in_qty' => '',
        ];

        if ($withValues) {
            $total['outlet_inventory_value'] = $summary['outlet_inventory_value'];
            $total['net_value_change'] = $summary['net_value_change'];
            $total['unvalued_movements_count'] = $summary['unvalued_movements_count'];
            $total['in_transit_out_value'] = $summary['in_transit_value'] ?? '';
            $total['in_transit_in_value'] = $summary['in_transit_value'] ?? '';
        }

        $rows[] = $total;

        return [
            'date_from' => $report['period']['date_from'],
            'date_to' => $report['period']['date_to'],
            'headers' => $headers,
            'rows' => $rows,
            'text_columns' => ['outlet_code', 'outlet_name', 'timezone'],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{period: array<string, mixed>, outlets: list<array{outlet: Outlet, timezone: string, range: ReportDateRange, window_start_utc: string, window_end_utc: string}>}
     */
    private function resolveScope(User $user, array $filters): array
    {
        $includeInactive = filter_var($filters['include_inactive'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $isAdmin = $user->roleValue() === Role::Admin->value;

        if ($includeInactive && ! $isAdmin) {
            throw new AccessDeniedHttpException('include_inactive_forbidden');
        }

        $selectedIds = array_values(array_unique(array_map(
            'intval',
            is_array($filters['outlet_ids'] ?? null) ? $filters['outlet_ids'] : []
        )));

        $accessibleActiveIds = array_map('intval', $this->access->accessibleOutletIds($user, true));
        $accessibleAllIds = array_map('intval', $this->access->accessibleOutletIds($user, false));
        $allowedIds = $includeInactive ? $accessibleAllIds : $accessibleActiveIds;

        if ($selectedIds !== []) {
            $unauthorized = array_values(array_diff($selectedIds, $accessibleAllIds));

            if ($unauthorized !== []) {
                throw new AccessDeniedHttpException('outlet_access_denied');
            }

            $disallowed = array_values(array_diff($selectedIds, $allowedIds));

            if ($disallowed !== []) {
                if ($isAdmin) {
                    throw ValidationException::withMessages([
                        'outlet_ids' => ['Inactive outlets require include_inactive=true.'],
                    ]);
                }

                throw new AccessDeniedHttpException('outlet_access_denied');
            }
        }

        $query = Outlet::query()->orderBy('code')->orderBy('id');

        if ($selectedIds !== []) {
            $query->whereIn('id', $selectedIds);
        } else {
            $query->whereIn('id', $allowedIds);
        }

        $outlets = $query->get();

        if ($outlets->isEmpty()) {
            if ($accessibleAllIds === []) {
                throw new AccessDeniedHttpException('no_assigned_outlet');
            }

            throw ValidationException::withMessages(['outlet_ids' => ['No outlets match the selected filters.']]);
        }

        $tzMode = (string) ($filters['tz_mode'] ?? 'outlet_local');
        $referenceTimezone = $tzMode === 'reference_tz'
            ? (string) ($filters['reference_timezone'] ?? config('app.timezone', 'UTC'))
            : null;

        $timezones = $tzMode === 'reference_tz'
            ? [$referenceTimezone]
            : $outlets->pluck('timezone')->map(static fn ($tz): string => (string) $tz)->unique()->values()->all();

        /** @var array<string, ReportDateRange> $rangesByTimezone */
        $rangesByTimezone = [];

        foreach ($timezones as $timezone) {
            $probe = new Outlet(['timezone' => $timezone]);
            $rangesByTimezone[$timezone] = $this->ranges->resolve($filters, $probe);
        }

        $scope = [];

        foreach ($outlets as $outlet) {
            $timezone = $tzMode === 'reference_tz' ? (string) $referenceTimezone : (string) $outlet->timezone;
            $range = $rangesByTimezone[$timezone];
            $scope[] = [
                'outlet' => $outlet,
                'timezone' => $timezone,
                'range' => $range,
                'window_start_utc' => $range->startUtc->toIso8601String(),
                'window_end_utc' => $range->endUtc->toIso8601String(),
            ];
        }

        $firstRange = $scope[0]['range'];
        $period = [
            'preset' => $firstRange->preset,
            'tz_mode' => $tzMode,
            'reference_timezone' => $referenceTimezone,
            'date_from' => $firstRange->dateFrom,
            'date_to' => $firstRange->dateTo,
            'granularity' => $firstRange->granularity,
            'days' => $firstRange->days,
        ];

        return ['period' => $period, 'outlets' => $scope];
    }

    /**
     * @param  array<string, mixed>  $scope
     */
    private function period(array $scope): array
    {
        return $scope['period'];
    }

    /**
     * @param  array<string, mixed>  $scope
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function meta(array $scope, array $filters): array
    {
        $outlets = [];

        foreach ($scope['outlets'] as $entry) {
            /** @var Outlet $outlet */
            $outlet = $entry['outlet'];
            /** @var ReportDateRange $range */
            $range = $entry['range'];
            $outlets[] = [
                'id' => (int) $outlet->id,
                'code' => (string) $outlet->code,
                'name' => (string) $outlet->name,
                'timezone' => $entry['timezone'],
                'is_active' => (bool) $outlet->is_active,
                'date_from' => $range->dateFrom,
                'date_to' => $range->dateTo,
                'window_start_utc' => $entry['window_start_utc'],
                'window_end_utc' => $entry['window_end_utc'],
            ];
        }

        return [
            'outlets' => $outlets,
            'total_outlets' => count($outlets),
            'include_inactive' => filter_var($filters['include_inactive'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'tz_mode' => $scope['period']['tz_mode'],
            'reference_timezone' => $scope['period']['reference_timezone'],
        ];
    }

    private function withValues(User $user): bool
    {
        return in_array($user->roleValue(), [Role::Admin->value, Role::Manager->value], true);
    }

    /**
     * @return array<string, string>
     */
    private function emptySalesSums(): array
    {
        $sums = [];

        foreach (self::SALES_SUM_KEYS as $key) {
            $sums[$key] = in_array($key, [
                'completed_order_count', 'costed_order_count', 'not_applicable_order_count',
            ], true) ? '0' : '0.00';
        }

        return $sums;
    }

    /**
     * @return array<string, string>
     */
    private function salesAggregate(ReportDateRange $range, int $outletId): array
    {
        $row = DB::table('orders')
            ->where('outlet_id', $outletId)
            ->where('status', Order::STATUS_COMPLETED)
            ->where('completed_at', '>=', $range->startUtc)
            ->where('completed_at', '<', $range->endUtc)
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

        $sums = [];

        foreach (self::SALES_SUM_KEYS as $key) {
            $value = $row->{$key} ?? 0;
            $sums[$key] = in_array($key, [
                'completed_order_count', 'costed_order_count', 'not_applicable_order_count',
            ], true)
                ? (string) (int) $value
                : ReportMath::money((string) $value);
        }

        return $sums;
    }

    /**
     * @param  array<string, string>  $sums
     * @return array<string, mixed>
     */
    private function salesSummary(array $sums): array
    {
        $completed = (int) $sums['completed_order_count'];
        $costed = (int) $sums['costed_order_count'];
        $grandTotal = ReportMath::money($sums['grand_total']);
        $costedNet = ReportMath::money($sums['costed_net_proceeds']);
        $costedHpp = ReportMath::money($sums['costed_total_hpp']);
        $margin = ReportMath::money(bcsub($costedNet, $costedHpp, BcMath::SCALE));
        $uncosted = max(0, $completed - $costed);

        return [
            'completed_order_count' => $completed,
            'subtotal_amount' => ReportMath::money($sums['subtotal_amount']),
            'service_charge_amount' => ReportMath::money($sums['service_charge_amount']),
            'item_tax_amount' => ReportMath::money($sums['item_tax_amount']),
            'service_charge_tax_amount' => ReportMath::money($sums['service_charge_tax_amount']),
            'tax_amount' => ReportMath::money($sums['tax_amount']),
            'rounding_amount' => ReportMath::money($sums['rounding_amount']),
            'grand_total' => $grandTotal,
            'commission_amount' => ReportMath::money($sums['commission_amount']),
            'net_proceeds' => ReportMath::money($sums['net_proceeds']),
            'merchant_payout_estimate' => ReportMath::money($sums['merchant_payout_estimate']),
            'aov_total' => $completed > 0
                ? BcMath::round(bcdiv($grandTotal, (string) $completed, BcMath::SCALE), BcMath::MONEY_SCALE)
                : null,
            'costed_order_count' => $costed,
            'uncosted_order_count' => $uncosted,
            'unvalued_order_count' => $uncosted,
            'not_applicable_order_count' => (int) $sums['not_applicable_order_count'],
            'hpp_coverage_percent' => $completed > 0 ? ReportMath::percent((string) $costed, (string) $completed) : null,
            'costed_net_proceeds' => $costedNet,
            'costed_total_hpp' => $costedHpp,
            'gross_margin_amount' => $margin,
            'gross_margin_pct' => ReportMath::percent($margin, $costedNet),
            'food_cost_pct' => ReportMath::percent($costedHpp, $costedNet),
        ];
    }

    /**
     * @return Collection<int, \stdClass>
     */
    private function salesTrend(ReportDateRange $range, int $outletId): Collection
    {
        $timezone = $range->timezone;

        return DB::table('orders')
            ->where('outlet_id', $outletId)
            ->where('status', Order::STATUS_COMPLETED)
            ->where('completed_at', '>=', $range->startUtc)
            ->where('completed_at', '<', $range->endUtc)
            ->selectRaw(
                "to_char(((completed_at AT TIME ZONE 'UTC') AT TIME ZONE ?), 'YYYY-MM-DD') as local_date,
                 COUNT(*) as completed_order_count,
                 COALESCE(SUM(grand_total), 0) as grand_total,
                 COALESCE(SUM(net_proceeds), 0) as net_proceeds",
                [$timezone]
            )
            ->groupByRaw("((completed_at AT TIME ZONE 'UTC') AT TIME ZONE ?)", [$timezone])
            ->orderBy('local_date')
            ->get();
    }

    private function inventoryMovements(ReportDateRange $range, int $outletId): ?object
    {
        return DB::table('stock_movements as sm')
            ->where('sm.outlet_id', $outletId)
            ->where('sm.created_at', '>=', $range->startUtc)
            ->where('sm.created_at', '<', $range->endUtc)
            ->selectRaw(
                "COUNT(*) AS movement_count,
                 COALESCE(SUM(sm.qty_delta), 0) AS net_qty_change,
                 COALESCE(SUM(CASE WHEN sm.movement_type IN ('IN','PURCHASE_IN','BONUS_IN','REFUND_RESTOCK') THEN sm.qty_delta ELSE 0 END), 0) AS inbound_qty,
                 COALESCE(SUM(CASE WHEN sm.movement_type IN ('OUT','MANUAL_OUT','SALE_OUT','WASTE_OUT','ADJUSTMENT','MANUAL_ADJUST','REVERSAL','SALE_REVERSAL') THEN sm.qty_delta ELSE 0 END), 0) AS outbound_qty,
                 COALESCE(SUM(CASE WHEN sm.movement_type = 'TRANSFER_IN' THEN sm.qty_delta ELSE 0 END), 0) AS transfer_in_qty,
                 COALESCE(SUM(CASE WHEN sm.movement_type = 'TRANSFER_OUT' THEN sm.qty_delta ELSE 0 END), 0) AS transfer_out_qty,
                 COALESCE(SUM(CASE WHEN sm.movement_type = 'TRANSFER_RETURN' THEN sm.qty_delta ELSE 0 END), 0) AS transfer_return_qty,
                 COUNT(*) FILTER (WHERE ".$this->unvaluedSql('sm').') AS unvalued_movements_count,
                 COALESCE(SUM(sm.value_delta) FILTER (WHERE NOT ('.$this->unvaluedSql('sm').')), 0) AS valued_value_delta'
            )
            ->first();
    }

    private function unvaluedSql(string $alias): string
    {
        return "{$alias}.cost_source IS NULL OR {$alias}.cost_source = 'legacy_unvalued'
            OR {$alias}.value_delta IS NULL OR {$alias}.unit_cost_snapshot IS NULL";
    }

    /**
     * @param  list<int>  $selectedIds
     * @return list<array<string, mixed>>
     */
    private function activeTransferRows(array $selectedIds): array
    {
        if ($selectedIds === []) {
            return [];
        }

        $transfers = StockTransfer::query()
            ->with(['sourceOutlet', 'destinationOutlet', 'items'])
            ->where('status', StockTransfer::STATUS_IN_TRANSIT)
            ->where(function ($query) use ($selectedIds): void {
                $query->whereIn('source_outlet_id', $selectedIds)
                    ->orWhereIn('destination_outlet_id', $selectedIds);
            })
            ->orderByDesc('dispatched_at')
            ->orderByDesc('id')
            ->get();

        $rows = [];

        foreach ($transfers as $transfer) {
            $items = [];
            $qty = '0.0000';

            foreach ($transfer->items as $item) {
                $isUnvalued = (bool) $item->is_unvalued
                    || $item->unit_cost_snapshot === null
                    || $item->line_value === null;

                $sentQty = BcMath::round((string) $item->sent_qty);
                $qty = $this->addQty($qty, $sentQty);
                $items[] = [
                    'qty' => $sentQty,
                    'valued' => ! $isUnvalued,
                    'value' => $isUnvalued ? null : ReportMath::money((string) $item->line_value),
                ];
            }

            $ageHours = $transfer->dispatched_at !== null
                ? round(max(0, $transfer->dispatched_at->diffInMinutes(now(), false) / 60), 2)
                : null;

            $rows[] = [
                'id' => (int) $transfer->id,
                'transfer_number' => (string) $transfer->transfer_number,
                'status' => (string) $transfer->status,
                'source_outlet_id' => (int) $transfer->source_outlet_id,
                'source_outlet_code' => $transfer->sourceOutlet instanceof Outlet ? (string) $transfer->sourceOutlet->code : '',
                'source_outlet_name' => $transfer->sourceOutlet instanceof Outlet ? (string) $transfer->sourceOutlet->name : '',
                'destination_outlet_id' => (int) $transfer->destination_outlet_id,
                'destination_outlet_code' => $transfer->destinationOutlet instanceof Outlet ? (string) $transfer->destinationOutlet->code : '',
                'destination_outlet_name' => $transfer->destinationOutlet instanceof Outlet ? (string) $transfer->destinationOutlet->name : '',
                'dispatched_at' => $transfer->dispatched_at?->toIso8601String(),
                'in_transit_age_hours' => $ageHours,
                'is_overdue_24h' => $ageHours !== null && $ageHours > 24,
                'is_critical_48h' => $ageHours !== null && $ageHours > 48,
                'item_count' => count($items),
                'total_qty' => $qty,
                'items' => $items,
            ];
        }

        return $rows;
    }

    /**
     * @return array{item_count: int, qty: string, valued_item_count: int, unvalued_item_count: int, valued_total: string}
     */
    private function emptyTransferTotals(): array
    {
        return [
            'item_count' => 0,
            'qty' => '0.0000',
            'valued_item_count' => 0,
            'unvalued_item_count' => 0,
            'valued_total' => '0.00',
        ];
    }

    /**
     * @param  array{item_count: int, qty: string, valued_item_count: int, unvalued_item_count: int, valued_total: string}  $totals
     * @param  list<array{qty: string, valued: bool, value: ?string}>  $items
     * @return array{item_count: int, qty: string, valued_item_count: int, unvalued_item_count: int, valued_total: string}
     */
    private function accumulateTransferTotals(array $totals, array $items): array
    {
        foreach ($items as $item) {
            $totals['item_count']++;
            $totals['qty'] = $this->addQty($totals['qty'], $item['qty']);

            if ($item['valued'] && $item['value'] !== null) {
                $totals['valued_item_count']++;
                $totals['valued_total'] = ReportMath::money(bcadd($totals['valued_total'], $item['value'], BcMath::SCALE));
            } else {
                $totals['unvalued_item_count']++;
            }
        }

        return $totals;
    }

    /**
     * @param  array{item_count: int, qty: string, valued_item_count: int, unvalued_item_count: int, valued_total: string}  $totals
     */
    private function transferValue(array $totals): ?string
    {
        if ($totals['item_count'] > 0 && $totals['valued_item_count'] === 0) {
            return null;
        }

        return ReportMath::money($totals['valued_total']);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function transferResponse(array $row, bool $withValues): array
    {
        $totals = $this->emptyTransferTotals();
        $totals = $this->accumulateTransferTotals($totals, $row['items']);

        $out = [
            'id' => $row['id'],
            'transfer_number' => $row['transfer_number'],
            'status' => $row['status'],
            'source_outlet_id' => $row['source_outlet_id'],
            'source_outlet_code' => $row['source_outlet_code'],
            'source_outlet_name' => $row['source_outlet_name'],
            'destination_outlet_id' => $row['destination_outlet_id'],
            'destination_outlet_code' => $row['destination_outlet_code'],
            'destination_outlet_name' => $row['destination_outlet_name'],
            'dispatched_at' => $row['dispatched_at'],
            'in_transit_age_hours' => $row['in_transit_age_hours'],
            'is_overdue_24h' => $row['is_overdue_24h'],
            'is_critical_48h' => $row['is_critical_48h'],
            'item_count' => $row['item_count'],
            'total_qty' => $row['total_qty'],
        ];

        if ($withValues) {
            $out['value'] = $this->transferValue($totals);
            $out['valued_item_count'] = $totals['valued_item_count'];
            $out['unvalued_item_count'] = $totals['unvalued_item_count'];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function salesExportRow(array $row): array
    {
        $out = [];

        foreach ([
            'outlet_code', 'outlet_name', 'timezone', 'date_from', 'date_to',
            'window_start_utc', 'window_end_utc', 'completed_order_count',
            'grand_total', 'net_proceeds', 'costed_order_count', 'uncosted_order_count',
            'costed_net_proceeds', 'costed_total_hpp', 'gross_margin_amount',
            'gross_margin_pct', 'food_cost_pct', 'aov_total',
        ] as $key) {
            $out[$key] = $row[$key] ?? '';
        }

        return $out;
    }

    private function addNumeric(string $left, string $right): string
    {
        if (! str_contains($left, '.') && ! str_contains($right, '.')) {
            return (string) ((int) $left + (int) $right);
        }

        return ReportMath::money(bcadd($left, $right, BcMath::SCALE));
    }

    private function addQty(string $left, string $right): string
    {
        return BcMath::round(bcadd($left, $right, BcMath::SCALE));
    }

    private function cashValueDelta(mixed $value): string
    {
        return ReportMath::money((string) ($value ?? '0'));
    }
}
