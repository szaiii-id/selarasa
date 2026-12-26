<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Purchasing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Purchasing\CancelGoodsReceiptRequest;
use App\Http\Requests\Purchasing\IndexGoodsReceiptRequest;
use App\Http\Requests\Purchasing\PostGoodsReceiptRequest;
use App\Http\Requests\Purchasing\StoreGoodsReceiptRequest;
use App\Http\Requests\Purchasing\UpdateGoodsReceiptRequest;
use App\Http\Resources\GoodsReceiptResource;
use App\Http\Resources\PurchaseOrderResource;
use App\Models\GoodsReceipt;
use App\Models\User;
use App\Services\PurchasingService;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class GoodsReceiptController extends Controller
{
    public function __construct(
        private readonly PurchasingService $service,
        private readonly OutletContext $outletContext,
    ) {}

    public function receivablePos(): AnonymousResourceCollection
    {
        $this->authorize('viewAny', GoodsReceipt::class);

        return PurchaseOrderResource::collection(
            $this->service->getReceivablePos($this->outletContext->id())
        );
    }

    public function index(IndexGoodsReceiptRequest $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', GoodsReceipt::class);
        $validated = $request->validated();
        $perPage = (int) ($validated['per_page'] ?? 15);
        $filters = collect($validated)->except(['page', 'per_page'])->reject(
            fn ($value) => $value === null || $value === ''
        )->all();

        return GoodsReceiptResource::collection(
            $this->service->getGoodsReceipts($this->outletContext->id(), $filters, $perPage)
        );
    }

    public function store(StoreGoodsReceiptRequest $request): JsonResponse
    {
        $this->authorize('create', GoodsReceipt::class);
        /** @var User $actor */
        $actor = $request->user();
        $receipt = $this->service->createGoodsReceipt($this->outletContext->id(), $request->validated(), $actor);

        return response()->json([
            'message' => 'Goods receipt draft created.',
            'data' => new GoodsReceiptResource($receipt),
        ], Response::HTTP_CREATED);
    }

    public function show(int $id): JsonResponse
    {
        $receipt = $this->service->findGoodsReceipt($id, $this->outletContext->id());
        $this->authorize('view', $receipt);

        return response()->json(['data' => new GoodsReceiptResource($receipt)]);
    }

    public function update(UpdateGoodsReceiptRequest $request, int $id): JsonResponse
    {
        $outletId = $this->outletContext->id();
        $existing = $this->service->findGoodsReceipt($id, $outletId);
        $this->authorize('update', $existing);
        /** @var User $actor */
        $actor = $request->user();
        $validated = $request->validated();
        $receipt = $this->service->updateGoodsReceipt(
            $id,
            $outletId,
            $validated,
            (int) $validated['version'],
            $actor,
        );

        return response()->json([
            'message' => 'Goods receipt draft updated.',
            'data' => new GoodsReceiptResource($receipt),
        ]);
    }

    public function post(PostGoodsReceiptRequest $request, int $id): JsonResponse
    {
        $outletId = $this->outletContext->id();
        $existing = $this->service->findGoodsReceipt($id, $outletId);
        $this->authorize('post', $existing);
        /** @var User $actor */
        $actor = $request->user();
        $result = $this->service->postGoodsReceipt(
            $id,
            $outletId,
            (int) $request->validated('version'),
            $this->requiredIdempotencyKey($request),
            $actor,
        );

        $response = response()->json([
            'message' => $result['replayed'] ? 'Goods receipt was already posted.' : 'Goods receipt posted.',
            'data' => new GoodsReceiptResource($result['receipt']),
        ]);

        if ($result['replayed']) {
            $response->header('Idempotent-Replay', 'true');
        }

        return $response;
    }

    public function cancel(CancelGoodsReceiptRequest $request, int $id): JsonResponse
    {
        $outletId = $this->outletContext->id();
        $existing = $this->service->findGoodsReceipt($id, $outletId);
        $this->authorize('cancel', $existing);
        /** @var User $actor */
        $actor = $request->user();
        $validated = $request->validated();
        $receipt = $this->service->cancelGoodsReceipt(
            $id,
            $outletId,
            (int) $validated['version'],
            (string) $validated['reason'],
            $actor,
        );

        return response()->json([
            'message' => 'Goods receipt cancelled.',
            'data' => new GoodsReceiptResource($receipt),
        ]);
    }

    private function requiredIdempotencyKey(Request $request): string
    {
        $key = $request->header('Idempotency-Key');

        if ($key === null) {
            throw ValidationException::withMessages([
                'idempotency_key' => ['The Idempotency-Key header is required for this request.'],
            ]);
        }

        $key = trim($key);

        if ($key === '' || mb_strlen($key) > 100) {
            throw ValidationException::withMessages([
                'idempotency_key' => ['The Idempotency-Key header must be 1-100 characters.'],
            ]);
        }

        return $key;
    }
}
