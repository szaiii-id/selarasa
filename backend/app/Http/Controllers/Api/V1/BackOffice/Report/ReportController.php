<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Report;

use App\DTOs\Report\ReportDateRange;
use App\Http\Controllers\Controller;
use App\Http\Requests\Report\ExportReportRequest;
use App\Http\Requests\Report\ProductsReportRequest;
use App\Http\Requests\Report\ReportRangeRequest;
use App\Http\Requests\Report\SalesReportRequest;
use App\Http\Requests\Report\ShiftsReportRequest;
use App\Models\Outlet;
use App\Services\Report\CsvExportService;
use App\Services\Report\ReportDateRangeResolver;
use App\Services\Report\ReportQueryService;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Back Office report endpoints (PRD-SR-REP-001).
 *
 * Outlet comes from OutletContext (Back Office default outlet); cashier is
 * denied by the route role group, inventory only reaches the warehouse
 * overview.
 */
class ReportController extends Controller
{
    public const EXPORT_LIMIT = 10000;

    public function __construct(
        private readonly ReportDateRangeResolver $ranges,
        private readonly ReportQueryService $reports,
        private readonly CsvExportService $csv,
        private readonly OutletContext $outletContext,
    ) {}

    public function dashboard(ReportRangeRequest $request): JsonResponse
    {
        $outlet = $this->outletContext->outlet();
        $range = $this->ranges->resolve($request->validated(), $outlet);

        return response()->json([
            'data' => $this->reports->dashboard($range, $outlet, $request->validated()),
        ]);
    }

    public function sales(SalesReportRequest $request): JsonResponse
    {
        $outlet = $this->outletContext->outlet();
        $range = $this->ranges->resolve($request->validated(), $outlet);

        return response()->json([
            'data' => $this->reports->sales($range, $outlet, $request->validated()),
        ]);
    }

    public function products(ProductsReportRequest $request): JsonResponse
    {
        $outlet = $this->outletContext->outlet();
        $range = $this->ranges->resolve($request->validated(), $outlet);
        $paginator = $this->reports->products($range, $outlet, $request->validated());

        return response()->json([
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'period' => $range->toArray(),
        ]);
    }

    public function shifts(ShiftsReportRequest $request): JsonResponse
    {
        $outlet = $this->outletContext->outlet();
        $range = $this->ranges->resolve($request->validated(), $outlet);
        $result = $this->reports->shifts($range, $outlet, $request->validated());
        $paginator = $result['shifts'];
        unset($result['shifts']);

        return response()->json([
            ...$result,
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function inventoryOverview(): JsonResponse
    {
        return response()->json([
            'data' => $this->reports->inventoryOverview($this->outletContext->outlet()),
        ]);
    }

    public function export(ExportReportRequest $request): StreamedResponse|JsonResponse
    {
        $outlet = $this->outletContext->outlet();
        $range = $this->ranges->resolve($request->validated(), $outlet);
        $filters = $request->validated();
        $type = (string) $filters['type'];

        return match ($type) {
            'sales' => $this->exportSales($range, $outlet, $filters),
            'products' => $this->exportProducts($range, $outlet, $filters),
            'shifts' => $this->exportShifts($range, $outlet, $filters),
            default => throw new \InvalidArgumentException("Unsupported export type [{$type}]."),
        };
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function exportSales(ReportDateRange $range, Outlet $outlet, array $filters): StreamedResponse
    {
        $report = $this->reports->sales($range, $outlet, $filters);
        $rows = [];

        foreach ($report['by_channel'] as $channel) {
            $rows[] = ['section' => 'channel', ...$channel];
        }

        $rows[] = [
            'section' => 'total',
            'channel_code' => 'TOTAL',
            'channel_name' => $outlet->name,
            'channel_type' => '',
            'order_count' => $report['summary']['completed_order_count'],
            'grand_total' => $report['summary']['grand_total'],
            'commission_amount' => $report['summary']['commission_amount'],
            'net_proceeds' => $report['summary']['net_proceeds'],
            'food_cost_percent' => $report['summary']['food_cost_percent'] ?? '',
            'hpp_coverage_percent' => $report['summary']['hpp_coverage_percent'] ?? '',
            'payment_method' => '',
            'total_amount' => '',
            'cash_received' => '',
            'change_amount' => '',
        ];

        foreach ($report['by_payment_method'] as $payment) {
            $rows[] = ['section' => 'payment', 'channel_code' => '', 'channel_name' => '', 'channel_type' => '', 'order_count' => $payment['order_count'], 'grand_total' => '', 'commission_amount' => '', 'net_proceeds' => '', 'food_cost_percent' => '', 'hpp_coverage_percent' => '', ...$payment];
        }

        $headers = [
            'section', 'channel_code', 'channel_name', 'channel_type', 'order_count',
            'grand_total', 'commission_amount', 'net_proceeds', 'food_cost_percent',
            'hpp_coverage_percent', 'payment_method', 'total_amount', 'cash_received', 'change_amount',
        ];

        return $this->csv->streamDownload(
            $this->filename('penjualan', $outlet, $range),
            $headers,
            $rows,
            ['channel_name', 'channel_code', 'payment_method'],
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function exportProducts(ReportDateRange $range, Outlet $outlet, array $filters): StreamedResponse|JsonResponse
    {
        if ($this->reports->productExportCount($range, $outlet, $filters) > self::EXPORT_LIMIT) {
            return $this->exportLimitExceeded();
        }

        $headers = [
            'group_id', 'group_by', 'product_name', 'variant_name', 'sku', 'quantity',
            'subtotal', 'line_count', 'costed_line_count', 'uncosted_line_count',
            'hpp_coverage_percent', 'costed_net_proceeds', 'costed_total_hpp',
            'gross_margin_amount', 'food_cost_percent', 'gross_margin_percent',
        ];

        return $this->csv->streamDownload(
            $this->filename('produk', $outlet, $range),
            $headers,
            $this->reports->productExportRows($range, $outlet, $filters),
            ['product_name', 'variant_name', 'sku'],
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function exportShifts(ReportDateRange $range, Outlet $outlet, array $filters): StreamedResponse|JsonResponse
    {
        if ($this->reports->shiftExportCount($range, $outlet, $filters) > self::EXPORT_LIMIT) {
            return $this->exportLimitExceeded();
        }

        $headers = [
            'reconciliation_id', 'shift_id', 'cashier_name', 'reconciliation_type',
            'reconciliation_status', 'opening_balance', 'cash_sales_gross',
            'aggregator_sales_total', 'cash_in_total', 'cash_out_total',
            'expected_balance', 'closing_balance', 'variance', 'variance_status',
            'requires_variance_note', 'post_close_void_count', 'post_close_void_total',
            'shift_ended_at', 'reconciled_at',
        ];

        return $this->csv->streamDownload(
            $this->filename('rekap-kas', $outlet, $range),
            $headers,
            $this->reports->shiftExportRows($range, $outlet, $filters),
            ['cashier_name', 'reconciliation_type', 'reconciliation_status', 'variance_status'],
        );
    }

    private function exportLimitExceeded(): JsonResponse
    {
        return response()->json([
            'code' => 'export_limit_exceeded',
            'message' => 'The report exceeds the 10.000 row export limit. Narrow the date range.',
        ], Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    private function filename(string $type, Outlet $outlet, ReportDateRange $range): string
    {
        return sprintf(
            'laporan-%s-%s-%s_%s.csv',
            $type,
            $outlet->code,
            $range->dateFrom,
            $range->dateTo,
        );
    }
}
