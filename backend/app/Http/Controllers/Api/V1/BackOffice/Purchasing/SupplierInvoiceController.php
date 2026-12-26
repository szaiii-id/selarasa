<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Purchasing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Purchasing\IndexSupplierInvoiceRequest;
use App\Http\Requests\Purchasing\StoreSupplierInvoiceRequest;
use App\Http\Requests\Purchasing\VoidSupplierInvoiceRequest;
use App\Http\Resources\SupplierInvoiceResource;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Services\Report\CsvExportService;
use App\Services\SupplierInvoiceService;
use App\Support\OutletContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SupplierInvoiceController extends Controller
{
    public function __construct(
        private readonly SupplierInvoiceService $service,
        private readonly CsvExportService $csv,
        private readonly OutletContext $outletContext,
    ) {}

    public function index(IndexSupplierInvoiceRequest $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', SupplierInvoice::class);
        $validated = $request->validated();
        $perPage = (int) ($validated['per_page'] ?? 15);
        $filters = collect($validated)->except(['page', 'per_page'])->reject(
            fn ($value) => $value === null || $value === ''
        )->all();

        return SupplierInvoiceResource::collection(
            $this->service->getInvoices($this->outletContext->id(), $filters, $perPage)
        );
    }

    public function store(StoreSupplierInvoiceRequest $request): JsonResponse
    {
        $this->authorize('create', SupplierInvoice::class);
        /** @var User $actor */
        $actor = $request->user();
        $invoice = $this->service->createInvoice($this->outletContext->id(), $request->validated(), $actor);

        return response()->json([
            'message' => 'Supplier invoice recorded.',
            'data' => new SupplierInvoiceResource($invoice),
        ], Response::HTTP_CREATED);
    }

    public function show(int $id): JsonResponse
    {
        $invoice = $this->service->findInvoice($id, $this->outletContext->id());
        $this->authorize('view', $invoice);

        return response()->json(['data' => new SupplierInvoiceResource($invoice)]);
    }

    public function void(VoidSupplierInvoiceRequest $request, int $id): JsonResponse
    {
        $outletId = $this->outletContext->id();
        $existing = $this->service->findInvoice($id, $outletId);
        $this->authorize('void', $existing);
        /** @var User $actor */
        $actor = $request->user();
        $validated = $request->validated();
        $invoice = $this->service->voidInvoice(
            $id,
            $outletId,
            (int) $validated['version'],
            (string) $validated['reason'],
            $actor,
        );

        return response()->json([
            'message' => 'Supplier invoice voided.',
            'data' => new SupplierInvoiceResource($invoice),
        ]);
    }

    public function export(IndexSupplierInvoiceRequest $request): StreamedResponse|JsonResponse
    {
        $this->authorize('export', SupplierInvoice::class);
        $outlet = $this->outletContext->outlet();
        $validated = $request->validated();
        $filters = collect($validated)->except(['page', 'per_page'])->reject(
            fn ($value) => $value === null || $value === ''
        )->all();

        $export = $this->service->exportInvoices((int) $outlet->id, $filters);
        if ($export['count'] > SupplierInvoiceService::EXPORT_LIMIT) {
            return response()->json([
                'code' => 'export_limit_exceeded',
                'message' => 'The supplier invoice export exceeds the 10.000 row limit. Narrow the filters.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $filename = sprintf(
            'supplier-invoices-%s-%s.csv',
            $outlet->code,
            CarbonImmutable::now($outlet->timezone)->format('Ymd'),
        );

        return $this->csv->streamDownload(
            $filename,
            $export['headers'],
            $export['rows'],
            $export['text_columns'],
        );
    }
}
