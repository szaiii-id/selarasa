<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Catalog;

use App\Http\Controllers\Controller;
use App\Http\Requests\Catalog\ExecuteBulkPricingRequest;
use App\Http\Requests\Catalog\SimulateBulkPricingRequest;
use App\Models\User;
use App\Services\SalesChannel\ChannelBulkPricingService;
use App\Services\SalesChannelService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bulk copy and markup of one channel's prices.
 *
 * The simulation is a dry run behind the catalog-preview throttle; the
 * execution requires an Idempotency-Key and writes one audit row.
 */
class ChannelBulkPricingController extends Controller
{
    public function __construct(
        protected SalesChannelService $channelService,
        protected ChannelBulkPricingService $bulkService,
    ) {}

    public function simulate(SimulateBulkPricingRequest $request, int $channel): JsonResponse
    {
        $salesChannel = $this->channelService->getById($channel);
        $this->authorize('updateChannelPrices', $salesChannel);

        return response()->json([
            'data' => $this->bulkService->simulate($salesChannel, $request->validated()),
        ], Response::HTTP_OK);
    }

    public function execute(ExecuteBulkPricingRequest $request, int $channel): JsonResponse
    {
        $salesChannel = $this->channelService->getById($channel);
        $this->authorize('updateChannelPrices', $salesChannel);

        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'data' => $this->bulkService->execute(
                $salesChannel,
                $request->validated(),
                $user,
                (string) $request->validated('idempotency_key'),
            ),
        ], Response::HTTP_OK);
    }
}
