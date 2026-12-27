<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\OfflineSync;

use App\Http\Controllers\Controller;
use App\Http\Requests\Offline\DeactivatePosDeviceRequest;
use App\Http\Requests\Offline\IndexOfflineSyncIssueRequest;
use App\Http\Requests\Offline\ResolveOfflineSyncIssueRequest;
use App\Http\Resources\OfflineSyncIssueResource;
use App\Http\Resources\PosDeviceResource;
use App\Models\User;
use App\Services\OfflineDeviceService;
use App\Services\OfflineOrderSyncService;
use App\Services\OfflineSyncReviewService;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Back Office review queue and POS device management (PRD-SR-OFF-001).
 */
class OfflineSyncController extends Controller
{
    public function __construct(
        private readonly OfflineSyncReviewService $review,
        private readonly OfflineDeviceService $devices,
        private readonly OfflineOrderSyncService $sync,
        private readonly OutletContext $outletContext,
    ) {}

    public function devices(Request $request): JsonResponse
    {
        $devices = $this->review->devices($this->outletContext->id());

        return response()->json([
            'data' => PosDeviceResource::collection($devices)->resolve($request),
        ]);
    }

    public function deactivateDevice(DeactivatePosDeviceRequest $request, int $id): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $validated = $request->validated();
        $device = $this->devices->deactivate(
            $this->outletContext->id(),
            $id,
            $actor,
            isset($validated['reason']) ? (string) $validated['reason'] : null,
        );

        return response()->json([
            'message' => 'POS device deactivated.',
            'data' => new PosDeviceResource($device),
        ]);
    }

    public function issues(IndexOfflineSyncIssueRequest $request): JsonResponse
    {
        $outletId = $this->outletContext->id();
        $validated = $request->validated();
        $perPage = (int) ($validated['per_page'] ?? 25);
        $filters = collect($validated)->except(['page', 'per_page'])->reject(
            static fn ($value): bool => $value === null || $value === ''
        )->all();

        $paginator = $this->review->issues($outletId, $filters, $perPage);

        return response()->json([
            'data' => OfflineSyncIssueResource::collection($paginator->items())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'open_needs_review' => $this->review->openNeedsReviewCount($outletId),
            ],
        ]);
    }

    public function retryStockDeduction(Request $request, int $id): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $result = $this->sync->retryStockDeduction($this->outletContext->id(), $id, $actor);

        return $this->issueActionResult($request, $result, $result['replayed']
            ? 'Stock deduction was already posted.'
            : 'Stock deduction retried successfully.');
    }

    public function resolveIssue(ResolveOfflineSyncIssueRequest $request, int $id): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $validated = $request->validated();
        $result = $this->sync->resolveIssue(
            $this->outletContext->id(),
            $id,
            $actor,
            (string) $validated['resolution_note'],
        );

        return $this->issueActionResult($request, $result, 'Offline sync issue resolved.');
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function issueActionResult(Request $request, array $result, string $message): JsonResponse
    {
        $order = $result['order'];

        return response()->json([
            'message' => $message,
            'data' => [
                'issue' => new OfflineSyncIssueResource($result['issue']),
                'order' => [
                    'id' => (int) $order->id,
                    'order_number' => (string) $order->order_number,
                    'inventory_deduction_status' => (string) $order->inventory_deduction_status,
                    'sync_review_status' => (string) $order->sync_review_status,
                ],
                'issues' => OfflineSyncIssueResource::collection($result['issues'])->resolve($request),
            ],
        ]);
    }
}
