<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\StockMovementRequestApproveRequest;
use App\Http\Requests\Inventory\StockMovementRequestIndexRequest;
use App\Http\Requests\Inventory\StockMovementRequestRejectRequest;
use App\Http\Resources\StockMovementRequestResource;
use App\Models\StockMovementRequest;
use App\Models\User;
use App\Services\InventoryService;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

class StockMovementRequestController extends Controller
{
    public function __construct(
        protected InventoryService $inventoryService
    ) {}

    /**
     * Queue of costed movements waiting for review (filterable by status).
     */
    public function index(StockMovementRequestIndexRequest $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', StockMovementRequest::class);

        $validated = $request->validated();

        $perPage = (int) ($validated['per_page'] ?? 15);

        $filters = collect($validated)
            ->except(['page', 'per_page'])
            ->reject(fn ($value) => $value === null || $value === '')
            ->all();

        $filters['outlet_id'] = app(OutletContext::class)->id();

        return StockMovementRequestResource::collection(
            $this->inventoryService->getPaginatedMovementRequests($perPage, $filters)
        );
    }

    public function approve(StockMovementRequestApproveRequest $request, int $id): JsonResponse
    {
        $movementRequest = $this->inventoryService->getMovementRequestById($id);
        if ((int) $movementRequest->outlet_id !== app(OutletContext::class)->id()) {
            abort(404);
        }
        $this->authorize('review', $movementRequest);

        /** @var User $reviewer */
        $reviewer = $request->user();

        $movementRequest = $this->inventoryService->approveMovementRequest(
            $id,
            $reviewer,
            $request->validated('review_note')
        );

        return response()->json([
            'message' => 'Stock movement request approved.',
            'data' => new StockMovementRequestResource($movementRequest),
        ], Response::HTTP_OK);
    }

    public function reject(StockMovementRequestRejectRequest $request, int $id): JsonResponse
    {
        $movementRequest = $this->inventoryService->getMovementRequestById($id);
        if ((int) $movementRequest->outlet_id !== app(OutletContext::class)->id()) {
            abort(404);
        }
        $this->authorize('review', $movementRequest);

        /** @var User $reviewer */
        $reviewer = $request->user();

        $movementRequest = $this->inventoryService->rejectMovementRequest(
            $id,
            $reviewer,
            (string) $request->validated('review_note')
        );

        return response()->json([
            'message' => 'Stock movement request rejected.',
            'data' => new StockMovementRequestResource($movementRequest),
        ], Response::HTTP_OK);
    }
}
