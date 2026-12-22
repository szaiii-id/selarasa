<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Catalog;

use App\Http\Controllers\Controller;
use App\Http\Requests\Catalog\IndexVariantChannelPriceRequest;
use App\Http\Requests\Catalog\UpdateChannelAvailabilityRequest;
use App\Http\Requests\Catalog\UpdateVariantChannelPriceRequest;
use App\Http\Resources\ChannelVariantPriceResource;
use App\Http\Resources\VariantChannelPriceResource;
use App\Models\User;
use App\Services\SalesChannel\ChannelVariantPriceService;
use App\Services\SalesChannelService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Per-channel prices and availability of product variants.
 *
 * Managers may maintain these (locked PRD rule), unlike the channel rates in
 * OutletSalesChannelController.
 */
class ChannelVariantPriceController extends Controller
{
    public function __construct(
        protected SalesChannelService $channelService,
        protected ChannelVariantPriceService $priceService,
    ) {}

    public function index(IndexVariantChannelPriceRequest $request, int $channel): AnonymousResourceCollection
    {
        $salesChannel = $this->channelService->getById($channel);
        $this->authorize('viewChannelPrices', $salesChannel);

        $validated = $request->validated();
        $filters = collect($validated)
            ->only(['search', 'product_id', 'availability'])
            ->reject(fn ($value) => $value === null || $value === '')
            ->all();

        if (filter_var($validated['all'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return ChannelVariantPriceResource::collection($this->priceService->all($salesChannel, $filters));
        }

        return ChannelVariantPriceResource::collection(
            $this->priceService->paginate($salesChannel, $filters, (int) ($validated['per_page'] ?? 15))
        );
    }

    public function update(UpdateVariantChannelPriceRequest $request, int $channel, int $variant): JsonResponse
    {
        $salesChannel = $this->channelService->getById($channel);
        $this->authorize('updateChannelPrices', $salesChannel);

        /** @var User $user */
        $user = $request->user();

        $row = $this->priceService->updatePrice(
            $salesChannel,
            $variant,
            (string) $request->validated('price'),
            (int) $request->validated('expected_version'),
            $user,
        );

        return response()->json([
            'message' => 'Channel price updated successfully.',
            'data' => new VariantChannelPriceResource($row),
        ], Response::HTTP_OK);
    }

    public function updateAvailability(UpdateChannelAvailabilityRequest $request, int $channel, int $variant): JsonResponse
    {
        $salesChannel = $this->channelService->getById($channel);
        $this->authorize('updateChannelPrices', $salesChannel);

        /** @var User $user */
        $user = $request->user();

        $row = $this->priceService->updateAvailability(
            $salesChannel,
            $variant,
            (bool) $request->validated('is_available_on_channel'),
            $request->validated('unavailable_reason') !== null
                ? (string) $request->validated('unavailable_reason')
                : null,
            (int) $request->validated('expected_version'),
            $user,
        );

        return response()->json([
            'message' => 'Channel availability updated successfully.',
            'data' => new VariantChannelPriceResource($row),
        ], Response::HTTP_OK);
    }
}
