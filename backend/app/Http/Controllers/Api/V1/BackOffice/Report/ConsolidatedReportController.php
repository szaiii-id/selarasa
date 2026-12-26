<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Report;

use App\Http\Controllers\Controller;
use App\Http\Requests\Report\ConsolidatedReportRequest;
use App\Models\User;
use App\Services\Report\ConsolidatedReportService;
use App\Services\Report\CsvExportService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Timezone-aware multi-outlet consolidated reports (PRD-SR-MOU-002).
 *
 * These routes live outside `outlet.context`: an inactive or missing
 * X-Outlet-Id header must never block a cross-outlet report.
 */
class ConsolidatedReportController extends Controller
{
    public function __construct(
        private readonly ConsolidatedReportService $reports,
        private readonly CsvExportService $csv,
    ) {}

    public function sales(ConsolidatedReportRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json($this->reports->sales($user, $request->validated()));
    }

    public function salesExport(ConsolidatedReportRequest $request): StreamedResponse|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $report = $this->reports->salesExport($user, $request->validated());

        if (count($report['rows']) > ConsolidatedReportService::EXPORT_LIMIT) {
            return $this->exportLimitExceeded();
        }

        return $this->csv->streamDownload(
            sprintf(
                'laporan-konsolidasi-penjualan-%s_%s.csv',
                $report['date_from'],
                $report['date_to'],
            ),
            $report['headers'],
            $report['rows'],
            $report['text_columns'],
        );
    }

    public function inventory(ConsolidatedReportRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json($this->reports->inventory($user, $request->validated()));
    }

    public function inventoryExport(ConsolidatedReportRequest $request): StreamedResponse|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $report = $this->reports->inventoryExport($user, $request->validated());

        if (count($report['rows']) > ConsolidatedReportService::EXPORT_LIMIT) {
            return $this->exportLimitExceeded();
        }

        return $this->csv->streamDownload(
            sprintf(
                'laporan-konsolidasi-stok-%s_%s.csv',
                $report['date_from'],
                $report['date_to'],
            ),
            $report['headers'],
            $report['rows'],
            $report['text_columns'],
        );
    }

    private function exportLimitExceeded(): JsonResponse
    {
        return response()->json([
            'code' => 'export_limit_exceeded',
            'message' => 'The consolidated report exceeds the 10.000 row export limit. Narrow the outlet selection or date range.',
        ], Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
