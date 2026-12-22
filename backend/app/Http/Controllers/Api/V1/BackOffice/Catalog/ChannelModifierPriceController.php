<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Catalog;

use App\Http\Controllers\Controller;
use App\Http\Requests\Catalog\IndexModifierChannelPriceRequest;
use App\Http\Requests\Catalog\UpdateChannelAvailabilityRequest;
use App\Http\Requests\Catalog\UpdateModifierChannelPriceRequest;
use App\Http\Resources\ChannelModifierPriceResource;
use App\Http\Resources\ModifierChannelPriceResource;
use App\Models\User;
use App\Services\SalesChannel\ChannelModifierPriceService;
use App\Services\SalesChannelService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Per-channel prices and availability of modifier options.
 */
class ChannelModifierPriceController extends Controller
{
    public function __construct(
        protected SalesChannelService $channelService,
        protected ChannelModifierPriceService $priceService,
    ) {}

    public function index(IndexModifierChannelPriceRequest $request, int $channel): AnonymousResourceCollection
    {
        $salesChannel = $this->channelService->getById($channel);
        $this->authorize('viewChannelPrices', $salesChannel);

        $validated = $request->validated();
        $filters = collect($validated)
            ->only(['search', 'modifier_group_id', 'availability'])
            ->reject(fn ($value) => $value === null || $value === '')
            ->all();

        if (filter_var($validated['all'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return ChannelModifierPriceResource::collection($this->priceService->all($salesChannel, $filters));
        }

        return ChannelModifierPriceResource::collection(
            $this->priceService->paginate($salesChannel, $filters, (int) ($validated['per_page'] ?? 15))
        );
    }

    public function update(UpdateModifierChannelPriceRequest $request, int $channel, int $option): JsonResponse
    {
        $salesChannel = $this->channelService->getById($channel);
        $this->authorize('updateChannelPrices', $salesChannel);

        /** @var User $user */
        $user = $request->user();

        $row = $this->priceService->updatePrice(
            $salesChannel,
            $option,
            (string) $request->validated('price_delta'),
            (int) $request->validated('expected_version'),
            $user,
        );

        return response()->json([
            'message' => 'Channel price updated successfully.',
            'data' => new ModifierChannelPriceResource($row),
        ], Response::HTTP_OK);
    }

    public function updateAvailability(UpdateChannelAvailabilityRequest $request, int $channel, int $option): JsonResponse
    {
        $salesChannel = $this->channelService->getById($channel);
        $this->authorize('updateChannelPrices', $salesChannel);

        /** @var User $user */
        $user = $request->user();

        $row = $this->priceService->updateAvailability(
            $salesChannel,
            $option,
            (bool) $request->validated('is_available_on_channel'),
            $request->validated('unavailable_reason') !== null
                ? (string) $request->validated('unavailable_reason')
                : null,
            (int) $request->validated('expected_version'),
            $user,
        );

        return response()->json([
            'message' => 'Channel availability updated successfully.',
            'data' => new ModifierChannelPriceResource($row),
        ], Response::HTTP_OK);
    }
}
