<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Report;

use App\DTOs\Report\ReportDateRange;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Requests\Report\InventoryAdjustmentsReportRequest;
use App\Http\Requests\Report\InventoryReportExportRequest;
use App\Http\Requests\Report\InventoryStockCardReportRequest;
use App\Http\Requests\Report\InventorySummaryReportRequest;
use App\Http\Requests\Report\InventoryVarianceReportRequest;
use App\Http\Requests\Report\InventoryWasteReportRequest;
use App\Models\Outlet;
use App\Services\Report\BomVarianceReportService;
use App\Services\Report\CsvExportService;
use App\Services\Report\InventoryReportQueryService;
use App\Services\Report\ReportDateRangeResolver;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Inventory operational report endpoints (PRD-SR-REP-002).
 *
 * Role projection is resolved server-side: admin/manager receive quantity and
 * valuation fields, inventory receives quantity-only payloads.
 */
class InventoryReportController extends Controller
{
    public function __construct(
        private readonly ReportDateRangeResolver $ranges,
        private readonly InventoryReportQueryService $reports,
        private readonly BomVarianceReportService $varianceReport,
        private readonly CsvExportService $csv,
        private readonly OutletContext $outletContext,
    ) {}

    public function summary(InventorySummaryReportRequest $request): JsonResponse
    {
        $outlet = $this->outletContext->outlet();
        $range = $this->ranges->resolve($request->validated(), $outlet);

        return response()->json(
            $this->reports->summary($range, $outlet, $request->validated(), $this->includeValues($request)),
        );
    }

    public function adjustments(InventoryAdjustmentsReportRequest $request): JsonResponse
    {
        $outlet = $this->outletContext->outlet();
        $range = $this->ranges->resolve($request->validated(), $outlet);

        return response()->json(
            $this->reports->adjustments($range, $outlet, $request->validated(), $this->includeValues($request)),
        );
    }

    public function waste(InventoryWasteReportRequest $request): JsonResponse
    {
        $outlet = $this->outletContext->outlet();
        $range = $this->ranges->resolve($request->validated(), $outlet);

        return response()->json(
            $this->reports->waste($range, $outlet, $request->validated(), $this->includeValues($request)),
        );
    }

    public function stockCard(InventoryStockCardReportRequest $request): JsonResponse
    {
        $outlet = $this->outletContext->outlet();
        $range = $this->ranges->resolve($request->validated(), $outlet);

        return response()->json(
            $this->reports->stockCard($range, $outlet, $request->validated(), $this->includeValues($request)),
        );
    }

    public function variance(InventoryVarianceReportRequest $request): JsonResponse
    {
        $outlet = $this->outletContext->outlet();
        $range = $this->ranges->resolve($request->validated(), $outlet);

        return response()->json(
            $this->varianceReport->variance(
                $range,
                $outlet,
                $request->validated(),
                $this->includeValues($request),
            ),
        );
    }

    public function export(InventoryReportExportRequest $request): StreamedResponse|JsonResponse
    {
        $outlet = $this->outletContext->outlet();
        $range = $this->ranges->resolve($request->validated(), $outlet);
        $filters = $request->validated();
        $type = (string) $filters['type'];

        $export = $type === 'variance'
            ? $this->varianceReport->export(
                $range,
                $outlet,
                $filters,
                $this->includeValues($request),
            )
            : $this->reports->exportData(
                $type,
                $range,
                $outlet,
                $filters,
                $this->includeValues($request),
            );

        if ($export['count'] > InventoryReportQueryService::EXPORT_LIMIT) {
            return $this->exportLimitExceeded();
        }

        return $this->csv->streamDownload(
            $this->filename($type, $outlet, $range),
            $export['headers'],
            $export['rows'],
            $export['text_columns'],
        );
    }

    private function includeValues(Request $request): bool
    {
        $role = $request->user()?->roleValue();

        return in_array($role, [Role::Admin->value, Role::Manager->value], true);
    }

    private function filename(string $type, Outlet $outlet, ReportDateRange $range): string
    {
        return sprintf(
            'laporan-inventory-%s-%s-%s_%s.csv',
            $type,
            $outlet->code,
            $range->dateFrom,
            $range->dateTo,
        );
    }

    private function exportLimitExceeded(): JsonResponse
    {
        return response()->json([
            'code' => 'export_limit_exceeded',
            'message' => 'The inventory report exceeds the 10.000 row export limit. Narrow the date range.',
        ], Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
