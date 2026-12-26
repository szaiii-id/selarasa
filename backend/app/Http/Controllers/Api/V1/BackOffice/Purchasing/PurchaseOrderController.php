<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Purchasing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Purchasing\IndexPurchaseOrderRequest;
use App\Http\Requests\Purchasing\PurchaseOrderActionRequest;
use App\Http\Requests\Purchasing\PurchaseOrderReasonRequest;
use App\Http\Requests\Purchasing\StorePurchaseOrderRequest;
use App\Http\Requests\Purchasing\UpdatePurchaseOrderRequest;
use App\Http\Resources\PurchaseOrderResource;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\PurchasingService;
use App\Services\Report\CsvExportService;
use App\Support\OutletContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PurchaseOrderController extends Controller
{
    public function __construct(
        private readonly PurchasingService $service,
        private readonly CsvExportService $csv,
        private readonly OutletContext $outletContext,
    ) {}

    public function index(IndexPurchaseOrderRequest $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', PurchaseOrder::class);
        $validated = $request->validated();
        $perPage = (int) ($validated['per_page'] ?? 15);
        $filters = collect($validated)->except(['page', 'per_page'])->reject(
            fn ($value) => $value === null || $value === ''
        )->all();

        return PurchaseOrderResource::collection(
            $this->service->getPurchaseOrders($this->outletContext->id(), $filters, $perPage)
        );
    }

    public function store(StorePurchaseOrderRequest $request): JsonResponse
    {
        $this->authorize('create', PurchaseOrder::class);
        /** @var User $actor */
        $actor = $request->user();
        $order = $this->service->createPurchaseOrder($this->outletContext->id(), $request->validated(), $actor);

        return response()->json([
            'message' => 'Purchase order draft created.',
            'data' => new PurchaseOrderResource($order),
        ], Response::HTTP_CREATED);
    }

    public function show(int $id): JsonResponse
    {
        $order = $this->service->findPurchaseOrder($id, $this->outletContext->id());
        $this->authorize('view', $order);

        return response()->json(['data' => new PurchaseOrderResource($order)]);
    }

    public function update(UpdatePurchaseOrderRequest $request, int $id): JsonResponse
    {
        $outletId = $this->outletContext->id();
        $existing = $this->service->findPurchaseOrder($id, $outletId);
        $this->authorize('update', $existing);
        /** @var User $actor */
        $actor = $request->user();
        $validated = $request->validated();
        $order = $this->service->updatePurchaseOrder(
            $id,
            $outletId,
            $validated,
            (int) $validated['version'],
            $actor,
        );

        return response()->json([
            'message' => 'Purchase order updated.',
            'data' => new PurchaseOrderResource($order),
        ]);
    }

    public function issue(PurchaseOrderActionRequest $request, int $id): JsonResponse
    {
        $outletId = $this->outletContext->id();
        $existing = $this->service->findPurchaseOrder($id, $outletId);
        $this->authorize('issue', $existing);
        /** @var User $actor */
        $actor = $request->user();
        $order = $this->service->issuePurchaseOrder($id, $outletId, (int) $request->validated('version'), $actor);

        return response()->json([
            'message' => 'Purchase order issued.',
            'data' => new PurchaseOrderResource($order),
        ]);
    }

    public function cancel(PurchaseOrderReasonRequest $request, int $id): JsonResponse
    {
        $outletId = $this->outletContext->id();
        $existing = $this->service->findPurchaseOrder($id, $outletId);
        $this->authorize('cancel', $existing);
        /** @var User $actor */
        $actor = $request->user();
        $validated = $request->validated();
        $order = $this->service->cancelPurchaseOrder(
            $id,
            $outletId,
            (int) $validated['version'],
            (string) $validated['reason'],
            $actor,
        );

        return response()->json([
            'message' => 'Purchase order cancelled.',
            'data' => new PurchaseOrderResource($order),
        ]);
    }

    public function shortClose(PurchaseOrderReasonRequest $request, int $id): JsonResponse
    {
        $outletId = $this->outletContext->id();
        $existing = $this->service->findPurchaseOrder($id, $outletId);
        $this->authorize('shortClose', $existing);
        /** @var User $actor */
        $actor = $request->user();
        $validated = $request->validated();
        $order = $this->service->shortClosePurchaseOrder(
            $id,
            $outletId,
            (int) $validated['version'],
            (string) $validated['reason'],
            $actor,
        );

        return response()->json([
            'message' => 'Purchase order short-closed.',
            'data' => new PurchaseOrderResource($order),
        ]);
    }

    public function export(IndexPurchaseOrderRequest $request): StreamedResponse|JsonResponse
    {
        $this->authorize('export', PurchaseOrder::class);
        $outlet = $this->outletContext->outlet();
        $validated = $request->validated();
        $filters = collect($validated)->except(['page', 'per_page'])->reject(
            fn ($value) => $value === null || $value === ''
        )->all();

        $export = $this->service->exportPurchaseOrders((int) $outlet->id, $filters);

        if ($export['count'] > PurchasingService::EXPORT_LIMIT) {
            return response()->json([
                'code' => 'export_limit_exceeded',
                'message' => 'The purchase order export exceeds the 10.000 row limit. Narrow the filters.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $filename = sprintf(
            'purchase-orders-%s-%s.csv',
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
