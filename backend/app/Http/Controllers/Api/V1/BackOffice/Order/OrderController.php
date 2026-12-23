<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Order;

use App\Http\Controllers\Controller;
use App\Http\Requests\Order\IndexOrderRequest;
use App\Http\Requests\Order\VoidOrderRequest;
use App\Http\Resources\OrderBackOfficeIndexResource;
use App\Http\Resources\OrderBackOfficeResource;
use App\Models\Order;
use App\Services\Order\OrderQueryService;
use App\Services\Order\OrderVoidService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Back Office order monitoring and void.
 */
class OrderController extends Controller
{
    public function __construct(
        private readonly OrderQueryService $queries,
        private readonly OrderVoidService $voids,
    ) {}

    public function index(IndexOrderRequest $request): AnonymousResourceCollection
    {
        $this->authorize('viewAnyBackOffice', Order::class);

        $orders = $this->queries->paginateForBackOffice(
            $request->validated(),
            (int) ($request->validated('per_page') ?? 15),
        );

        return OrderBackOfficeIndexResource::collection($orders);
    }

    public function show(int $order): JsonResponse
    {
        $model = $this->queries->findForBackOffice($order);

        $this->authorize('viewBackOffice', $model);

        // The stock trail is a reference-based relation, attached here so the
        // resource can expose it without querying on its own.
        $model->setRelation('stockMovements', $this->queries->stockMovementsFor($model));

        return response()->json(['data' => new OrderBackOfficeResource($model)]);
    }

    /**
     * Void an order: reverses every SALE_OUT and bumps the version. A replay
     * with the same Idempotency-Key returns 200 + `Idempotent-Replay`.
     */
    public function void(VoidOrderRequest $request, int $order): JsonResponse
    {
        $model = $this->queries->findForBackOffice($order);

        $this->authorize('void', $model);

        $result = $this->voids->void(
            $model,
            (int) $request->validated('expected_version'),
            (string) $request->validated('reason'),
            (string) $request->validated('idempotency_key'),
            $request->user(),
        );

        $model = $result->order;
        $model->setRelation('stockMovements', $this->queries->stockMovementsFor($model));

        $response = response()->json(
            ['data' => new OrderBackOfficeResource($model)],
            Response::HTTP_OK,
        );

        if ($result->replayed) {
            $response->header('Idempotent-Replay', 'true');
        }

        return $response;
    }
}
