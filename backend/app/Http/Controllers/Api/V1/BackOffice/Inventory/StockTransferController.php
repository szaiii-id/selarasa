<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\CancelStockTransferRequest;
use App\Http\Requests\Inventory\IndexStockTransferRequest;
use App\Http\Requests\Inventory\ReceiveStockTransferRequest;
use App\Http\Requests\Inventory\StockTransferActionRequest;
use App\Http\Requests\Inventory\StoreStockTransferRequest;
use App\Http\Requests\Inventory\UpdateStockTransferRequest;
use App\Http\Resources\StockTransferResource;
use App\Models\StockTransfer;
use App\Models\User;
use App\Services\StockTransferService;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class StockTransferController extends Controller
{
    public function __construct(private readonly StockTransferService $service) {}

    public function index(IndexStockTransferRequest $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', StockTransfer::class);
        $validated = $request->validated();
        $perPage = (int) ($validated['per_page'] ?? 15);

        $filters = collect($validated)->except(['page', 'per_page'])->reject(
            fn ($value) => $value === null || $value === ''
        )->all();

        return StockTransferResource::collection(
            $this->service->getPaginated(app(OutletContext::class)->id(), $perPage, $filters)
        );
    }

    public function store(StoreStockTransferRequest $request): JsonResponse
    {
        $this->authorize('create', StockTransfer::class);
        /** @var User $actor */
        $actor = $request->user();
        $transfer = $this->service->create($actor, app(OutletContext::class)->id(), $request->validated());

        return response()->json([
            'message' => 'Stock transfer draft created.',
            'data' => new StockTransferResource($transfer),
        ], Response::HTTP_CREATED);
    }

    public function show(int $id): JsonResponse
    {
        $transfer = $this->service->findForOutlet($id, app(OutletContext::class)->id());
        $this->authorize('view', $transfer);
        $transfer = $this->service->show($id, app(OutletContext::class)->id());

        return response()->json(['data' => new StockTransferResource($transfer)], Response::HTTP_OK);
    }

    public function update(UpdateStockTransferRequest $request, int $id): JsonResponse
    {
        $outletId = app(OutletContext::class)->id();
        $existing = $this->service->findForOutlet($id, $outletId);
        $this->authorize('update', $existing);

        /** @var User $actor */
        $actor = $request->user();
        $validated = $request->validated();
        $transfer = $this->service->update($id, $actor, $outletId, (int) $validated['version'], $validated);

        return response()->json([
            'message' => 'Stock transfer draft updated.',
            'data' => new StockTransferResource($transfer),
        ], Response::HTTP_OK);
    }

    public function dispatch(StockTransferActionRequest $request, int $id): JsonResponse
    {
        $outletId = app(OutletContext::class)->id();
        $existing = $this->service->findForOutlet($id, $outletId);
        $this->authorize('dispatch', $existing);

        /** @var User $actor */
        $actor = $request->user();
        $result = $this->service->dispatch(
            $id,
            $actor,
            $outletId,
            (int) $request->validated('version'),
            $this->requiredIdempotencyKey($request),
        );

        $response = response()->json([
            'message' => $result['replayed'] ? 'Stock transfer was already dispatched.' : 'Stock transfer dispatched.',
            'data' => new StockTransferResource($result['transfer']),
        ], Response::HTTP_OK);

        if ($result['replayed']) {
            $response->header('Idempotent-Replay', 'true');
        }

        return $response;
    }

    public function receive(ReceiveStockTransferRequest $request, int $id): JsonResponse
    {
        $outletId = app(OutletContext::class)->id();
        $existing = $this->service->findForOutlet($id, $outletId);
        $this->authorize('receive', $existing);

        /** @var User $actor */
        $actor = $request->user();
        $result = $this->service->receive(
            $id,
            $actor,
            $outletId,
            (int) $request->validated('version'),
            $this->requiredIdempotencyKey($request),
            $request->validated(),
        );

        $response = response()->json([
            'message' => $result['replayed'] ? 'Stock transfer was already received.' : 'Stock transfer received.',
            'data' => new StockTransferResource($result['transfer']),
        ], Response::HTTP_OK);

        if ($result['replayed']) {
            $response->header('Idempotent-Replay', 'true');
        }

        return $response;
    }

    public function cancel(CancelStockTransferRequest $request, int $id): JsonResponse
    {
        $outletId = app(OutletContext::class)->id();
        $existing = $this->service->findForOutlet($id, $outletId);
        $this->authorize('cancel', $existing);

        /** @var User $actor */
        $actor = $request->user();
        $validated = $request->validated();
        $transfer = $this->service->cancel(
            $id,
            $actor,
            $outletId,
            (int) $validated['version'],
            (string) $validated['cancel_reason'],
        );

        return response()->json([
            'message' => 'Stock transfer cancelled.',
            'data' => new StockTransferResource($transfer),
        ], Response::HTTP_OK);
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
