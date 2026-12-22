<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Catalog;

use App\Http\Controllers\Controller;
use App\Http\Requests\Catalog\UpdateOutletSalesChannelRequest;
use App\Http\Resources\OutletSalesChannelResource;
use App\Models\User;
use App\Services\OutletSalesChannelService;
use App\Services\SalesChannelService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Per-outlet configuration of one sales channel (rates, tax flags, active).
 *
 * Reads are 404 when the current outlet has no row; the explicit PUT creates
 * it. Writes are authorized against the parent sales channel.
 */
class OutletSalesChannelController extends Controller
{
    public function __construct(
        protected SalesChannelService $channelService,
        protected OutletSalesChannelService $outletChannelService,
    ) {}

    public function show(int $channel): JsonResponse
    {
        $salesChannel = $this->channelService->getById($channel);
        $this->authorize('view', $salesChannel);

        $config = $this->outletChannelService->currentForChannel($salesChannel);

        return response()->json([
            'data' => new OutletSalesChannelResource($config),
        ], Response::HTTP_OK);
    }

    public function update(UpdateOutletSalesChannelRequest $request, int $channel): JsonResponse
    {
        $salesChannel = $this->channelService->getById($channel);
        $this->authorize('updateOutletConfiguration', $salesChannel);

        /** @var User $user */
        $user = $request->user();

        $config = $this->outletChannelService->updateForChannel(
            $salesChannel,
            $request->validated(),
            $user,
            (int) $request->validated('expected_version'),
        );

        return response()->json([
            'message' => 'Outlet sales channel configuration updated successfully.',
            'data' => new OutletSalesChannelResource($config),
        ], Response::HTTP_OK);
    }
}
