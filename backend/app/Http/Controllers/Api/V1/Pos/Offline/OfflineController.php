<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Pos\Offline;

use App\Http\Controllers\Controller;
use App\Http\Requests\Offline\RegisterPosDeviceRequest;
use App\Http\Requests\Offline\SyncOfflineOrdersRequest;
use App\Http\Resources\PosDeviceResource;
use App\Models\PosDevice;
use App\Models\User;
use App\Services\OfflineCatalogService;
use App\Services\OfflineDeviceService;
use App\Services\OfflineOrderSyncService;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * POS offline-first endpoints (PRD-SR-OFF-001).
 *
 * Register and bootstrap run behind `pos.shift` (the open shift is the outlet
 * source); sync deliberately runs without it so an outbox can be uploaded
 * after the shift was closed or force-closed.
 */
class OfflineController extends Controller
{
    public function __construct(
        private readonly OfflineCatalogService $catalog,
        private readonly OfflineDeviceService $devices,
        private readonly OfflineOrderSyncService $sync,
        private readonly OutletContext $outletContext,
    ) {}

    public function registerDevice(RegisterPosDeviceRequest $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $outlet = $this->outletContext->outlet();
        $validated = $request->validated();
        $device = $this->devices->register(
            $outlet,
            $actor,
            (string) $validated['device_uuid'],
            isset($validated['label']) ? (string) $validated['label'] : null,
        );

        return response()->json([
            'message' => 'POS device registered.',
            'data' => new PosDeviceResource($device),
        ], Response::HTTP_CREATED);
    }

    public function bootstrap(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'device_uuid' => ['sometimes', 'nullable', 'uuid'],
        ]);

        $outlet = $this->outletContext->outlet();
        $device = null;

        if (isset($validated['device_uuid'])) {
            $device = PosDevice::query()
                ->where('outlet_id', $outlet->id)
                ->where('device_uuid', strtolower((string) $validated['device_uuid']))
                ->first();
        }

        return response()->json([
            'data' => $this->catalog->bootstrap($outlet, $device),
        ]);
    }

    public function syncOrders(SyncOfflineOrdersRequest $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        return response()->json([
            'data' => $this->sync->syncOrders($request->validated(), $actor),
        ]);
    }
}
