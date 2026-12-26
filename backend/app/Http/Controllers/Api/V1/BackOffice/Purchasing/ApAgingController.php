<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Purchasing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Purchasing\ApAgingRequest;
use App\Models\SupplierInvoice;
use App\Services\Report\CsvExportService;
use App\Services\SupplierInvoiceService;
use App\Support\OutletContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ApAgingController extends Controller
{
    public function __construct(
        private readonly SupplierInvoiceService $service,
        private readonly CsvExportService $csv,
        private readonly OutletContext $outletContext,
    ) {}

    public function index(ApAgingRequest $request): JsonResponse
    {
        $this->authorize('viewAny', SupplierInvoice::class);
        $validated = $request->validated();
        $filters = collect($validated)->except(['format'])->all();

        return response()->json($this->service->getApAging($this->outletContext->id(), $filters));
    }

    public function export(ApAgingRequest $request): StreamedResponse|JsonResponse
    {
        $this->authorize('export', SupplierInvoice::class);
        $outlet = $this->outletContext->outlet();
        $validated = $request->validated();
        $filters = collect($validated)->except(['format'])->all();
        $export = $this->service->exportApAging((int) $outlet->id, $filters);
        if ($export['count'] > SupplierInvoiceService::EXPORT_LIMIT) {
            return response()->json([
                'code' => 'export_limit_exceeded',
                'message' => 'The AP aging export exceeds the 10.000 row limit. Narrow the filters.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $asOf = isset($filters['as_of_date']) && $filters['as_of_date'] !== ''
            ? (string) $filters['as_of_date']
            : CarbonImmutable::now($outlet->timezone)->format('Y-m-d');
        $filename = sprintf('ap-aging-%s-%s.csv', $outlet->code, $asOf);

        return $this->csv->streamDownload(
            $filename,
            $export['headers'],
            $export['rows'],
            $export['text_columns'],
        );
    }
}
