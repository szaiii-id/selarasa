<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Pos\Catalog;

use App\Http\Controllers\Controller;
use App\Http\Requests\Pos\IndexPosCatalogRequest;
use App\Http\Resources\PosCatalogProductResource;
use App\Services\PosCatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Channel-aware catalog for the POS, scoped to the outlet of the open shift.
 */
class PosCatalogController extends Controller
{
    public function __construct(
        private readonly PosCatalogService $catalog,
    ) {}

    public function channels(): JsonResponse
    {
        return response()->json([
            'data' => $this->catalog->channels()->map(fn ($channel) => [
                'id' => $channel->id,
                'code' => $channel->code,
                'name' => $channel->name,
                'is_default' => $channel->is_default,
            ])->values(),
        ], Response::HTTP_OK);
    }

    public function categories(Request $request): JsonResponse
    {
        $channel = $this->catalog->resolveChannel($request->integer('channel_id') ?: null);

        return response()->json([
            'data' => $this->catalog->categories($channel)->map(fn ($category) => [
                'id' => $category->id,
                'name' => $category->name,
            ])->values(),
        ], Response::HTTP_OK);
    }

    public function index(IndexPosCatalogRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $channel = $this->catalog->resolveChannel(
            isset($validated['channel_id']) ? (int) $validated['channel_id'] : null
        );

        $filters = collect($validated)
            ->only(['search', 'category_id'])
            ->reject(fn ($value) => $value === null || $value === '')
            ->all();

        $result = $this->catalog->products($channel, $filters, (int) ($validated['per_page'] ?? 20));

        return response()->json([
            'data' => PosCatalogProductResource::collection($result['data'])->resolve($request),
            'meta' => $result['meta'],
        ], Response::HTTP_OK);
    }
}
