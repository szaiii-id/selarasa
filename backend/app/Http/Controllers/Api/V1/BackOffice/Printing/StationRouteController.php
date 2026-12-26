<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Printing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Printing\StoreStationRouteRequest;
use App\Http\Requests\Printing\UpdateStationRouteRequest;
use App\Http\Resources\PrintStationRouteResource;
use App\Models\PrintStationRoute;
use App\Services\Printing\PrintJobService;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StationRouteController extends Controller
{
    public function __construct(
        private readonly PrintJobService $printing,
        private readonly OutletContext $outletContext,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', PrintStationRoute::class);

        $routes = $this->printing->routesForOutlet($this->outletContext->id(), true);

        return response()->json([
            'data' => PrintStationRouteResource::collection($routes)->resolve($request),
        ]);
    }

    public function store(StoreStationRouteRequest $request): JsonResponse
    {
        $this->authorize('create', PrintStationRoute::class);

        $route = $this->printing->createRoute(
            $this->outletContext->id(),
            $request->validated(),
            $request->user(),
        );

        return response()->json([
            'message' => 'Station route created.',
            'data' => new PrintStationRouteResource($route),
        ], 201);
    }

    public function update(UpdateStationRouteRequest $request, int $id): JsonResponse
    {
        $route = $this->findRoute($id);
        $this->authorize('update', $route);

        $updated = $this->printing->updateRoute($route, $request->validated(), $request->user());

        return response()->json([
            'message' => 'Station route updated.',
            'data' => new PrintStationRouteResource($updated),
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $route = $this->findRoute($id);
        $this->authorize('delete', $route);

        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
        ]);

        $this->printing->deleteRoute($route, (int) $data['expected_version']);

        return response()->json([
            'message' => 'Station route deleted.',
        ]);
    }

    private function findRoute(int $id): PrintStationRoute
    {
        return PrintStationRoute::query()
            ->where('outlet_id', $this->outletContext->id())
            ->findOrFail($id);
    }
}
