<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Pos\Order;

use App\DTOs\Order\CheckoutOrderData;
use App\DTOs\Order\QuoteOrderData;
use App\Http\Controllers\Controller;
use App\Http\Requests\Order\IndexOrderRequest;
use App\Http\Requests\Order\QuoteOrderRequest;
use App\Http\Requests\Order\StoreOrderRequest;
use App\Http\Resources\OrderPosIndexResource;
use App\Http\Resources\OrderPosResource;
use App\Http\Resources\QuoteOrderResource;
use App\Models\Order;
use App\Services\Order\OrderCheckoutService;
use App\Services\Order\OrderQueryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * POS order endpoints: quote, checkout and the active shift's history.
 * Every route here runs behind `pos.shift`, so an outlet is always resolved
 * from the cashier's open shift.
 */
class OrderController extends Controller
{
    public function __construct(
        private readonly OrderCheckoutService $checkout,
        private readonly OrderQueryService $queries,
    ) {}

    /**
     * Read-only bill preview for the payment drawer (no Idempotency-Key).
     */
    public function quote(QuoteOrderRequest $request): JsonResponse
    {
        $this->authorize('quote', Order::class);

        $result = $this->checkout->quote(
            QuoteOrderData::fromArray($request->validated()),
            $request->user(),
        );

        return response()->json(['data' => new QuoteOrderResource($result)]);
    }

    /**
     * Atomic checkout. The same Idempotency-Key and payload replay the
     * original order with an `Idempotent-Replay` header.
     */
    public function store(StoreOrderRequest $request): JsonResponse
    {
        $this->authorize('create', Order::class);

        $result = $this->checkout->checkout(
            CheckoutOrderData::fromArray($request->validated()),
            (string) $request->validated('idempotency_key'),
            $request->user(),
        );

        $response = response()->json(
            [
                'data' => new OrderPosResource($result->order),
                'open_drawer' => $result->openDrawer,
                'partially_paid' => $result->partiallyPaid,
            ],
            Response::HTTP_CREATED,
        );

        if ($result->replayed) {
            $response->header('Idempotent-Replay', 'true');
        }

        return $response;
    }

    /**
     * Order history of the user's open shift.
     */
    public function index(IndexOrderRequest $request): AnonymousResourceCollection
    {
        $this->authorize('viewAnyPos', Order::class);

        $orders = $this->queries->paginateForUser(
            (string) $request->user()->getAuthIdentifier(),
            $request->validated(),
            (int) ($request->validated('per_page') ?? 15),
        );

        return OrderPosIndexResource::collection($orders);
    }

    /**
     * One order of the user's open shift; orders of other shifts are a
     * generic 404.
     */
    public function show(Request $request, int $order): JsonResponse
    {
        $model = $this->queries->findForUser(
            (string) $request->user()->getAuthIdentifier(),
            $order,
        );

        $this->authorize('viewPos', $model);

        return response()->json(['data' => new OrderPosResource($model)]);
    }
}
