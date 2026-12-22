<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Catalog;

use App\Http\Controllers\Controller;
use App\Http\Requests\Catalog\IndexSalesChannelRequest;
use App\Http\Requests\Catalog\StoreSalesChannelRequest;
use App\Http\Requests\Catalog\UpdateSalesChannelRequest;
use App\Http\Resources\SalesChannelResource;
use App\Models\User;
use App\Services\SalesChannelService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

class SalesChannelController extends Controller
{
    public function __construct(
        protected SalesChannelService $channelService
    ) {}

    public function index(IndexSalesChannelRequest $request): AnonymousResourceCollection
    {
        $validated = $request->validated();

        $filters = collect($validated)
            ->only(['search', 'is_active', 'channel_type'])
            ->reject(fn ($value) => $value === null || $value === '')
            ->all();

        // Dropdown mode: the whole (filtered) list, no pagination meta.
        if (filter_var($validated['all'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return SalesChannelResource::collection($this->channelService->all($filters));
        }

        $perPage = (int) ($validated['per_page'] ?? 15);

        return SalesChannelResource::collection($this->channelService->paginate($filters, $perPage));
    }

    public function store(StoreSalesChannelRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $channel = $this->channelService->create($request->validated(), $user);

        return response()->json([
            'message' => 'Sales channel created successfully.',
            'data' => new SalesChannelResource($channel),
        ], Response::HTTP_CREATED);
    }

    public function show(int $channel): JsonResponse
    {
        $model = $this->channelService->getById($channel);
        $this->authorize('view', $model);

        return response()->json([
            'data' => new SalesChannelResource($model),
        ], Response::HTTP_OK);
    }

    public function update(UpdateSalesChannelRequest $request, int $channel): JsonResponse
    {
        $model = $this->channelService->getById($channel);
        $this->authorize('update', $model);

        $updated = $this->channelService->update(
            $channel,
            $request->validated(),
            (int) $request->validated('expected_version'),
        );

        return response()->json([
            'message' => 'Sales channel updated successfully.',
            'data' => new SalesChannelResource($updated),
        ], Response::HTTP_OK);
    }

    public function destroy(int $channel): JsonResponse
    {
        $model = $this->channelService->getById($channel);
        $this->authorize('delete', $model);

        $this->channelService->delete($channel);

        return response()->json([
            'message' => 'Sales channel deleted successfully.',
        ], Response::HTTP_OK);
    }
}
