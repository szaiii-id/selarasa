<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\DismissRefundRestockRequest;
use App\Http\Resources\RefundRestockResource;
use App\Services\Payment\RefundRestockService;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Back Office refund restock queue: list, retry deferred and dismiss
 * (PRD-SR-PAY-002 §8).
 */
class RefundRestockController extends Controller
{
    public function __construct(
        private readonly RefundRestockService $restocks,
        private readonly OutletContext $outletContext,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', 'nullable', 'string', 'in:pending_gateway,posted,deferred,cancelled'],
            'order_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $paginator = $this->restocks->paginate(
            $this->outletContext->id(),
            $filters,
            (int) ($request->query('per_page', 15)),
        );

        return response()->json([
            'data' => RefundRestockResource::collection($paginator->items())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $item = $this->restocks->find($this->outletContext->id(), $id);

        return response()->json(['data' => new RefundRestockResource($item)]);
    }

    public function retry(Request $request, int $id): JsonResponse
    {
        $item = $this->restocks->retry($this->outletContext->id(), $id, $request->user());

        return response()->json([
            'message' => 'Refund restock retried.',
            'data' => new RefundRestockResource($item->load(['order', 'orderItem', 'refund', 'events'])),
        ]);
    }

    public function dismiss(DismissRefundRestockRequest $request, int $id): JsonResponse
    {
        $item = $this->restocks->dismiss(
            $this->outletContext->id(),
            $id,
            (string) $request->validated('resolution_note'),
            $request->user(),
        );

        return response()->json([
            'message' => 'Refund restock dismissed.',
            'data' => new RefundRestockResource($item->load(['order', 'orderItem', 'refund', 'events'])),
        ], Response::HTTP_OK);
    }
}
