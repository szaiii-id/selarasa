<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Kds;

use App\Http\Controllers\Controller;
use App\Http\Requests\Kds\UpdateKdsRoutesRequest;
use App\Http\Resources\KdsStationRouteResource;
use App\Models\KdsStationRoute;
use App\Services\Kds\KdsStationService;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StationRouteController extends Controller
{
    public function __construct(
        private readonly KdsStationService $stations,
        private readonly OutletContext $outletContext,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', KdsStationRoute::class);

        return response()->json([
            'data' => KdsStationRouteResource::collection(
                $this->stations->routesForOutlet($this->outletContext->id()),
            )->resolve($request),
        ]);
    }

    public function update(UpdateKdsRoutesRequest $request): JsonResponse
    {
        $this->authorize('update', KdsStationRoute::class);

        $routes = $this->stations->replaceRoutes(
            $this->outletContext->id(),
            $request->validated('routes'),
        );

        return response()->json([
            'message' => 'KDS station routes updated.',
            'data' => KdsStationRouteResource::collection($routes)->resolve($request),
        ]);
    }
}
